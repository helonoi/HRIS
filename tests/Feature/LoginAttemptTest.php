<?php

// Semua pengguna dan password di sini karangan. Batas kode login dua langkah diuji di AdminPanelLimitTest.

use App\Filament\Auth\Login;
use App\Filament\Auth\PasswordAttempts;
use App\Models\User;
use Filament\Livewire\Notifications;
use Filament\Panel;
use Illuminate\Cache\RateLimiter as PembatasLaravel;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Tests\Feature\PeramburUji;

/** Akun yang tidak boleh masuk panel. */
final class PenggunaTanpaPanelUji extends User
{
    protected $table = 'users';

    public function canAccessPanel(Panel $panel): bool
    {
        return false;
    }
}

const GAGAL_UJI_LOGIN = 'Kredensial yang diberikan tidak dapat ditemukan.';
const DIBATASI_UJI_LOGIN = 'Terlalu banyak permintaan Silakan coba lagi dalam N detik.';

/** Jawaban satu percobaan login: pesan di formulir, pemberitahuan tanpa angkanya, atau `berhasil` bila passwordnya diterima. */
function cobaUjiLogin(string $email, string $password = 'password-salah', ?string $ip = null): string
{
    $browser = new PeramburUji(test()->target, $ip ?? fake()->unique()->ipv4());
    $jawaban = $browser->isiPassword($email, $password)->assertOk();
    $pesan = array_merge(...array_values($browser->galat(Login::class)));

    // Browser asli mengambil isi pemberitahuannya lewat permintaan kedua.
    if (($kiriman = $jawaban->headers->get('X-Filament-Notifications')) !== null) {
        $html = $browser->panggil(Notifications::class, 'pullNotifications', [], [[$kiriman]])->assertOk()->json('components.0.effects.html');
        $pesan[] = preg_replace(['/\s+/', '/\d+/'], [' ', 'N'], trim(strip_tags($html)));
    }

    // Dialihkan ke panel, atau diminta mengisi kode login dua langkah.
    if ($jawaban->json('components.0.effects.redirect') === url('/admin')
        || json_decode($browser->snapshot[Login::class], true)['data']['userUndertakingMultiFactorAuthentication'] !== null) {
        $pesan[] = 'berhasil';
    }

    return implode('|', $pesan);
}

test('percobaan keenam untuk satu akun ditolak dari IP mana pun walau password benar', function () {
    $user = User::factory()->withRole()->create(['email' => 'siti.fiktif@example.com']);

    // Cara menulis email yang berbeda tetap akun yang sama.
    foreach (['siti.fiktif@example.com', 'SITI.fiktif@example.com', ' siti.fiktif@example.com', 'siti.fiktif@Example.com ', 'siti.fiktif@example.com'] as $email) {
        expect(cobaUjiLogin($email))->toBe(GAGAL_UJI_LOGIN);
    }
    expect(cobaUjiLogin($user->email, 'password'))->toBe(DIBATASI_UJI_LOGIN)
        ->and(cobaUjiLogin(User::factory()->withRole()->create()->email, 'password'))->toBe('berhasil');

    $this->travel(61)->seconds();
    expect(cobaUjiLogin($user->email, 'password'))->toBe('berhasil');
});

test('percobaan ke-21 dalam satu jam untuk satu akun ditolak', function () {
    $user = User::factory()->withRole()->create();

    foreach (range(1, 20) as $ke) {
        expect(cobaUjiLogin($user->email))->toBe(GAGAL_UJI_LOGIN);
        $ke % 5 === 0 && $this->travel(61)->seconds();
    }
    expect(cobaUjiLogin($user->email, 'password'))->toBe(DIBATASI_UJI_LOGIN);

    $this->travel(56)->minutes();
    expect(cobaUjiLogin($user->email, 'password'))->toBe('berhasil');
});

test('login yang berhasil dan isian yang ditolak formulir tidak dihitung', function () {
    $biasa = User::factory()->withRole()->create();
    $duaLangkah = User::factory()->withRole()->withAppAuthentication()->create();

    foreach ([$biasa, $duaLangkah] as $user) {
        foreach ([...array_fill(0, 4, 'password-salah'), ...array_fill(0, 6, 'password'), ...array_fill(0, 6, '')] as $password) {
            cobaUjiLogin($user->email, $password);
        }
        expect(cobaUjiLogin($user->email))->toBe(GAGAL_UJI_LOGIN)
            ->and(cobaUjiLogin($user->email))->toBe(DIBATASI_UJI_LOGIN);
    }
});

test('kode login dua langkah tetap diterima selama percobaan password untuk akunnya dibatasi', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $browser = new PeramburUji($this);
    $browser->isiPassword($user->email);

    foreach (range(1, 6) as $ke) {
        $jawaban = cobaUjiLogin($user->email);
    }
    $browser->isiKode(PeramburUji::kode($user));

    expect($jawaban)->toBe(DIBATASI_UJI_LOGIN)->and($browser->sudahMasuk())->toBeTrue();
});

test('sepuluh orang bisa login dalam semenit dari satu IP, dan percobaan ke-31 dari IP itu ditolak', function () {
    $semua = User::factory(10)->withRole()->create();

    foreach ($semua as $user) {
        expect(cobaUjiLogin($user->email, 'password', '203.0.113.9'))->toBe('berhasil');
    }
    foreach (range(11, 30) as $ke) {
        expect(cobaUjiLogin("orang{$ke}@example.com", ip: '203.0.113.9'))->toBe(GAGAL_UJI_LOGIN);
    }
    expect(cobaUjiLogin($semua[0]->email, 'password', '203.0.113.9'))->toBe(DIBATASI_UJI_LOGIN)
        ->and(cobaUjiLogin($semua[0]->email, 'password', '203.0.113.10'))->toBe('berhasil');
});

test('jawabannya sama untuk akun yang ada, tidak ada, dan tidak boleh masuk panel', function () {
    $terdaftar = User::factory()->withRole()->create()->email;
    $jawaban = fn (string $email, string $password = 'password-salah'): array => array_map(fn () => cobaUjiLogin($email, $password), range(1, 6));
    $semua = [$jawaban($terdaftar), $jawaban('tidak-ada@example.com')];

    // Passwordnya benar, tetapi akunnya ditolak panel.
    config(['auth.providers.users.model' => PenggunaTanpaPanelUji::class]);
    $semua[] = $jawaban(User::factory()->create()->email, 'password');

    expect($semua)->toBe(array_fill(0, 3, [...array_fill(0, 5, GAGAL_UJI_LOGIN), DIBATASI_UJI_LOGIN]));
});

test('email yang bukan teks tidak bisa dipakai menghindari batas', function (mixed $email) {
    $browser = new PeramburUji($this);
    $browser->isiPassword('', lain: ['data.email' => $email]);

    expect($browser->galat(Login::class))->toBe(['data.email' => ['Alamat email wajib diisi.']]);
})->with([[['siti.fiktif@example.com', ['s' => 'str']]], [['siti.fiktif@example.com']], [123]]);

test('login yang gagal ditahan setengah detik', function () {
    expect(config('auth.timebox_duration'))->toBe(500_000);

    foreach ([User::factory()->withRole()->create()->email, 'tidak-ada@example.com'] as $email) {
        $browser = new PeramburUji($this);
        $browser->buka('/admin/login');
        Sleep::fake(false);
        $awal = microtime(true);
        $browser->panggil(Login::class, 'authenticate', ['data.email' => $email, 'data.password' => 'password-salah']);

        expect(microtime(true) - $awal)->toBeGreaterThanOrEqual(0.5);
    }
});

test('email dan password tidak ada di log maupun Redis', function () {
    $awalan = 'uji-login-'.bin2hex(random_bytes(8)).':';
    $log = sys_get_temp_dir()."/{$awalan}log";
    config([
        'cache.default' => 'redis', 'cache.prefix' => $awalan, 'session.driver' => 'redis',
        'logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug',
    ]);
    RateLimiter::swap(new PembatasLaravel(Cache::store('redis')));
    $email = User::factory()->withRole()->create(['email' => 'siti.fiktif@example.com'])->email;

    foreach ([...array_fill(0, 6, 'password-salah'), 'password'] as $password) {
        $jawaban = cobaUjiLogin($email, $password);
    }
    cobaUjiLogin('tidak-ada@example.com');
    Log::debug('penanda uji');
    $isi = '';

    // Sesi ada di koneksi `default`, cache di `cache`. Nama kuncinya sudah berawalan milik klien, yang ditambahkan lagi oleh get().
    foreach (['default', 'cache'] as $koneksi) {
        foreach (Redis::connection($koneksi)->command('keys', ["*{$awalan}*"]) as $nama) {
            $nama = strstr($nama, $awalan);
            $isi .= "{$koneksi} {$nama} ".Redis::connection($koneksi)->command('get', [$nama])."\n";
            Redis::connection($koneksi)->command('del', [$nama]);
        }
    }
    $catatan = file_get_contents($log);
    unlink($log);

    // Isinya benar-benar terbaca: sesi, batas per IP, dan batas per akun.
    expect($jawaban)->toBe(DIBATASI_UJI_LOGIN)->and($catatan)->toContain('penanda uji')
        ->and($isi)->toContain('_token', 'livewire-rate-limiter', 'password-attempts:'.hash_hmac('sha256', $email, config('app.key')));

    foreach (['siti.fiktif', 'tidak-ada', 'password-salah', hash('sha256', $email), sha1($email), md5($email)] as $rahasia) {
        expect($isi)->not->toContain($rahasia)->and($catatan)->not->toContain($rahasia);
    }
});

test('percobaan yang belum selesai diperiksa ikut dihitung, dan batasnya bergeser', function () {
    $this->freezeSecond();
    $batas = app(PasswordAttempts::class);
    $pesan = fn (string $tiket): int => $batas->reserve('siti.fiktif@example.com', $tiket);

    expect(array_map($pesan, ['a', 'b', 'c']))->toBe([0, 0, 0]);
    $this->travel(50)->seconds();
    expect(array_map($pesan, ['d', 'e', 'f']))->toBe([0, 0, 10]);

    $batas->release('siti.fiktif@example.com', 'a');
    $batas->release('siti.fiktif@example.com', 'tidak-ada');
    expect(array_map($pesan, ['g', 'h']))->toBe([0, 10]);

    // Hanya dua yang lewat semenit, jadi hanya dua tempat yang terbuka.
    $this->travel(10)->seconds();
    expect(array_map($pesan, ['i', 'j', 'k']))->toBe([0, 0, 50]);
});

test('percobaan ditolak bila hitungannya terus dipegang proses lain', function () {
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('password-attempts:'.hash_hmac('sha256', 'siti.fiktif@example.com', config('app.key')).':lock', 60)->get();

    expect(app(PasswordAttempts::class)->reserve('siti.fiktif@example.com', 'a'))->toBe(1);
});

test('hanya lima dari 160 percobaan serentak di delapan proses yang diterima', function () {
    $env = ['CACHE_STORE' => 'redis', 'CACHE_PREFIX' => 'uji-login-'.bin2hex(random_bytes(8)).':'];
    $kode = 'require "vendor/autoload.php"; (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
        .'$batas = app(App\Filament\Auth\PasswordAttempts::class); cache()->get("pemanasan"); time_sleep_until((float) $argv[1]);'
        .'for ($i = 0; $i < 20; $i++) { echo $batas->reserve("siti.fiktif@example.com", bin2hex(random_bytes(16))) === 0 ? "+" : "-"; }';
    $mulai = (string) (microtime(true) + 2);

    $hasil = Process::pool(function (Pool $pool) use ($env, $kode, $mulai) {
        foreach (range(1, 8) as $ke) {
            $pool->path(base_path())->env($env)->command([PHP_BINARY, '-r', $kode, $mulai]);
        }
    })->start()->wait()->collect()->map->output()->implode('');

    expect(count_chars($hasil, 1))->toBe([ord('+') => 5, ord('-') => 155]);
});
