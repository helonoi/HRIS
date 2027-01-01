<?php

// Semua pengguna, password, dan kode di sini karangan. Kode dari aplikasi authenticator dibuat PeramburUji.

use App\Filament\Auth\Login;
use App\Models\User;
use App\Modules\Core\Actions\ChangeUserRoles;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication as SetUpPage;
use Filament\Pages\Dashboard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Tests\Feature\PeramburUji;

use function Filament\get_authorization_response;

final class ModelTanpaPolicyUjiPanel extends Model {}

test('tamu dialihkan ke halaman login', function (string $alamat) {
    new PeramburUji($this)->buka($alamat)->assertRedirect('/admin/login');
})->with(['/admin', PeramburUji::PEMASANGAN]);

test('tidak ada pendaftaran atau reset password', function (string $alamat) {
    new PeramburUji($this)->buka($alamat)->assertNotFound();
})->with(['/admin/register', '/admin/password-reset/request', '/admin/password-reset/reset']);

test('pengguna tanpa login dua langkah hanya bisa membuka halaman pemasangan', function () {
    $browser = new PeramburUji($this);
    $browser->isiPassword(User::factory()->withRole()->create()->email);

    $browser->buka('/admin')->assertRedirect(PeramburUji::PEMASANGAN);
    $browser->buka(PeramburUji::PEMASANGAN)->assertOk()->assertSee('Aplikasi authenticator');
});

test('halaman yang sudah terbuka ikut tertutup lewat Livewire', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $browser = new PeramburUji($this)->masuk($user);
    $browser->buka('/admin')->assertOk();
    $browser->panggil(Dashboard::class, '$refresh')->assertOk();
    $komponen = array_keys($browser->snapshot);

    // Login dua langkahnya dicabut dari tempat lain, sementara halamannya masih terbuka.
    $user->saveAppAuthenticationSecret(null);
    foreach ($komponen as $nama) {
        $browser->panggil($nama, '$refresh')->assertRedirect(PeramburUji::PEMASANGAN);
    }

    $browser->kirim('POST', '/admin/logout');
    foreach ($komponen as $nama) {
        $browser->panggil($nama, '$refresh')->assertRedirect('/admin/login');
    }
});

test('pengguna tanpa peran ditolak dengan pesan yang sama dengan password salah', function () {
    [$tanpaPeran, $berperan] = [User::factory()->create(), User::factory()->withRole()->create()];
    $browser = new PeramburUji($this);
    $browser->isiPassword($berperan->email, 'password-salah');
    $salah = $browser->galat(Login::class);
    $browser->isiPassword($tanpaPeran->email);

    expect($salah)->toHaveKey('data.email')
        ->and($browser->galat(Login::class))->toBe($salah);
    $browser->buka('/admin')->assertRedirect('/admin/login');
});

test('peran yang dicabut langsung menutup panel, juga halaman yang sudah terbuka', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $browser = new PeramburUji($this)->masuk($user);
    $browser->buka('/admin')->assertOk();
    $browser->panggil(Dashboard::class, '$refresh')->assertOk();

    // Dicabut orang lain, sementara halamannya masih terbuka.
    Auth::setUser(User::factory()->create());
    app(ChangeUserRoles::class)->handle($user, revoke: $user->roles->all());

    $browser->panggil(Dashboard::class, '$refresh')->assertForbidden();
    foreach (['/admin', '/admin/profile', PeramburUji::PEMASANGAN] as $alamat) {
        $browser->buka($alamat)->assertForbidden();
    }
});

test('pemasangan login dua langkah membuka panel dan memberi recovery code', function () {
    $user = User::factory()->withRole()->create();
    $browser = new PeramburUji($this);
    $browser->isiPassword($user->email);
    $browser->buka(PeramburUji::PEMASANGAN);
    $browser->panggil(SetUpPage::class, 'mountAction', [], ['setUpAppAuthentication', [], ['schemaComponent' => 'content.app']]);

    $tersandi = json_decode($browser->snapshot[SetUpPage::class], true)['data']['mountedActions'][0][0][0]['arguments'][0]['encrypted'];
    ['secret' => $rahasia, 'recoveryCodes' => $pemulihan] = decrypt($tersandi);
    $kirim = fn (string $kode, string $password) => $browser->panggil(SetUpPage::class, 'callMountedAction', $browser->isianTombol(['code' => $kode, 'password' => $password]));

    $kirim('000000', 'password');
    $kirim(PeramburUji::kode($rahasia), 'password-salah');
    expect($user->fresh()->getAppAuthenticationSecret())->toBeNull();

    $kode = PeramburUji::kode($rahasia);
    $kirim($kode, 'password');
    expect($user->fresh()->getAppAuthenticationSecret())->toBe($rahasia)
        ->and($pemulihan)->toHaveCount(8)
        ->and($browser->sudahMasuk())->toBeTrue();

    // Kode pemasangan tidak bisa dipakai lagi untuk login.
    $lain = new PeramburUji($this);
    $lain->isiPassword($user->email);
    $lain->isiKode($kode);
    expect($lain->sudahMasuk())->toBeFalse();
});

test('kode diminta lagi setelah logout, dan kode lama ditolak', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $kode = PeramburUji::kode($user);
    $browser = new PeramburUji($this);

    $browser->isiPassword($user->email);
    expect($browser->sudahMasuk())->toBeFalse();
    $browser->isiPassword($user->email);
    $browser->isiKode($kode);
    expect($browser->sudahMasuk())->toBeTrue();

    $browser->kirim('POST', '/admin/logout')->assertRedirect('/admin/login');
    $browser->isiPassword($user->email);
    expect($browser->sudahMasuk())->toBeFalse();
    $browser->isiPassword($user->email);
    $browser->isiKode($kode);
    expect($browser->galat(Login::class))->toHaveKey('data.multiFactor.app.code')
        ->and($browser->sudahMasuk())->toBeFalse();

    $browser->masuk($user, langkah: 1);
    expect($browser->sudahMasuk())->toBeTrue();
});

test('satu kode hanya membuka satu dari dua login yang sama-sama menunggu', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $kode = PeramburUji::kode($user);
    $semua = [new PeramburUji($this), new PeramburUji($this, '198.51.100.7')];

    foreach ($semua as $browser) {
        $browser->isiPassword($user->email);
    }
    foreach ($semua as $browser) {
        $browser->isiKode($kode);
    }

    expect($semua[0]->sudahMasuk())->toBeTrue()
        ->and($semua[1]->sudahMasuk())->toBeFalse();
});

test('kode salah dan kode di luar 30 detik ditolak', function (Closure $kode) {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $browser = new PeramburUji($this);
    $browser->isiPassword($user->email);
    $browser->isiKode($kode($user));

    expect($browser->galat(Login::class))->toHaveKey('data.multiFactor.app.code')
        ->and($browser->sudahMasuk())->toBeFalse();
})->with([
    'kosong' => [fn () => ''],
    'salah' => [fn (User $user) => sprintf('%06d', ((int) PeramburUji::kode($user) + 1) % 1000000)],
    'satu menit lalu' => [fn (User $user) => PeramburUji::kode($user, -2)],
    // Tiga langkah, supaya tetap di luar batas bila waktunya berganti di tengah tes.
    'satu setengah menit lagi' => [fn (User $user) => PeramburUji::kode($user, 3)],
]);

test('pilihan "ingat saya" tidak ada dan diabaikan bila dikirim paksa', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $semula = $user->getRememberToken();
    $browser = new PeramburUji($this);
    $browser->buka('/admin/login')->assertOk()->assertDontSee('data.remember', false)->assertDontSee('Ingat saya');

    $browser->isiPassword($user->email, lain: ['data.remember' => true]);
    $browser->isiKode(PeramburUji::kode($user));

    expect($browser->sudahMasuk())->toBeTrue()
        ->and(array_filter(array_keys($browser->cookie), fn (string $nama) => str_starts_with($nama, 'remember')))->toBe([])
        ->and($user->fresh()->getRememberToken())->toBe($semula);
});

test('model tanpa policy menjadi galat, bukan diizinkan', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    Route::get('/uji-tanpa-policy', fn () => get_authorization_response('viewAny', ModelTanpaPolicyUjiPanel::class)->allowed())->middleware('panel:admin');

    $this->actingAs($user)->withoutExceptionHandling()->get('/uji-tanpa-policy');
})->throws(LogicException::class, 'Strict authorization mode is enabled');
