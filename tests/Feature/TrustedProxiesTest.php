<?php

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** IP di access_logs setelah satu request HTTP, dengan TRUSTED_PROXIES dibaca lewat file config. */
function ipTercatatLewatProxy(string $dipercaya, string $pengirim, string $diteruskan): ?string
{
    // Laravel membaca $_SERVER lebih dulu daripada isi .env.
    $_SERVER['TRUSTED_PROXIES'] = $dipercaya;
    config(['trustedproxy' => require config_path('trustedproxy.php')]);

    $pengguna = User::factory()->create();
    Route::get('/uji-proxy', fn () => app(AccessLogger::class)->record($pengguna, AccessAction::View, $pengguna));
    test()->withServerVariables(['REMOTE_ADDR' => $pengirim])
        ->get('/uji-proxy', ['X-Forwarded-For' => $diteruskan])->assertOk();

    return DB::table('access_logs')->sole()->ip_address;
}

beforeEach(function () {
    $this->envLama = $_SERVER['TRUSTED_PROXIES'] ?? null;
});

afterEach(function () {
    $_SERVER['TRUSTED_PROXIES'] = $this->envLama;
    if ($this->envLama === null) {
        unset($_SERVER['TRUSTED_PROXIES']);
    }
    // Daftar proxy disimpan statis, dan -1 adalah nilai awal dari Symfony.
    Request::setTrustedProxies([], -1);
});

it('mencatat IP pengguna bila permintaan datang dari proxy yang dipercaya', function (string $dipercaya, string $pengirim, string $diteruskan, string $tercatat) {
    expect(ipTercatatLewatProxy($dipercaya, $pengirim, $diteruskan))->toBe($tercatat);
})->with([
    'satu alamat' => ['192.0.2.10', '192.0.2.10', '203.0.113.9', '203.0.113.9'],
    'alamat kedua, dengan spasi dan koma sisa' => [' 192.0.2.10 , 192.0.2.11 ,', '192.0.2.11', '203.0.113.9', '203.0.113.9'],
    'CIDR' => ['10.20.0.0/16', '10.20.30.40', '203.0.113.9', '203.0.113.9'],
    'prefix terpanjang' => ['192.0.2.10/32,2001:db8:a::1/128', '192.0.2.10', '203.0.113.9', '203.0.113.9'],
    'IPv6' => ['2001:db8:a::1', '2001:db8:a::1', '2001:db8:b::9', '2001:db8:b::9'],
    'CIDR IPv6' => ['192.0.2.10,2001:db8:a::/48', '2001:db8:a::7', '2001:db8:b::9', '2001:db8:b::9'],
    'bagian kiri dipalsukan pengguna' => ['192.0.2.10', '192.0.2.10', '198.51.100.66, 203.0.113.9', '203.0.113.9'],
    'dua proxy, bagian kiri dipalsukan' => ['192.0.2.10,10.20.0.0/16', '192.0.2.10', '198.51.100.66, 203.0.113.9, 10.20.0.5', '203.0.113.9'],
]);

it('mengabaikan header dari alamat yang tidak dipercaya', function (string $dipercaya, string $pengirim) {
    expect(ipTercatatLewatProxy($dipercaya, $pengirim, '203.0.113.9'))->toBe($pengirim);
})->with([
    'alamat lain' => ['192.0.2.10', '192.0.2.11'],
    'di luar CIDR' => ['10.20.0.0/16', '10.21.0.1'],
    'IPv6 di luar CIDR' => ['2001:db8:a::/48', '2001:db8:b::1'],
]);

it('selalu mengabaikan header bila TRUSTED_PROXIES kosong', function (string $kosong) {
    expect(ipTercatatLewatProxy($kosong, '192.0.2.10', '203.0.113.9'))->toBe('192.0.2.10')
        // Bukan null: Laravel memercayai semua proxy bila nilainya null di Laravel Cloud, Forge, atau Vapor.
        ->and(config('trustedproxy.proxies'))->toBe([]);
})->with(['', ' ', ' , ']);

it('menolak menyala dan menyebut letak entri yang salah', function (string $nilai, string $letak) {
    $_SERVER['TRUSTED_PROXIES'] = $nilai;
    $app = require base_path('bootstrap/app.php');
    // Tanpa ini, .env dimuat ulang dan menimpa nilai di atas.
    $app->loadEnvironmentFrom('tidak-ada');

    // Lewat HTTP, karena exception yang terlalu dini di sana tertutup galat lain.
    $respons = $app->make(Kernel::class)->handle(Request::create('/up'));

    expect($respons->getStatusCode())->toBe(500)
        ->and($respons->exception->getMessage())->toStartWith("TRUSTED_PROXIES ditolak di entri ke-{$letak}:");
})->with(function () {
    $terlarang = [
        '*', '**', 'REMOTE_ADDR', '0.0.0.0/0', '::/0',
        // Ejaan lain untuk "siapa saja", dan kata khusus milik Symfony.
        '10.0.0.1/0', '0.0.0.0/00', '::0/0', '2001:db8::/000', 'private_ranges', 'PRIVATE_SUBNETS',
        // Diabaikan Symfony tanpa pesan, sehingga yang tercatat IP proxy.
        'proxy.example.com', '192.0.2.300', '192.0.2.0/33', '2001:db8::/129', '192.0.2.0/', '192.0.2.0/-1', '192.0.2.0/ 24', '192.0.2.0/24/8', '192.0.2.10 192.0.2.11', '0',
    ];

    foreach ($terlarang as $nilai) {
        yield $nilai => [$nilai, '1'];
    }

    foreach (array_slice($terlarang, 0, 5) as $nilai) {
        yield "{$nilai} di depan" => ["{$nilai},192.0.2.10", '1'];
        yield "{$nilai} di tengah" => ["192.0.2.10, {$nilai} ,10.0.0.0/8", '2'];
        yield "{$nilai} di belakang" => ["192.0.2.10,{$nilai}", '2'];
    }

    yield 'dua entri salah' => ['*,192.0.2.10,::/0', '1, 3'];
});
