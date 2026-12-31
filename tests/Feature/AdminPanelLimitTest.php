<?php

// Semua pengguna, password, dan kode di sini karangan.

use App\Filament\Auth\Login;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Feature\PeramburUji;

test('recovery code hanya berlaku sekali', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('pemulihan-satu'), Hash::make('pemulihan-dua')]);

    $coba = function (string $kode) use ($user): bool {
        $browser = new PeramburUji($this);
        $browser->isiPassword($user->email);
        $browser->isiKodePemulihan($kode);

        return $browser->sudahMasuk();
    };

    expect($coba('pemulihan-tiga'))->toBeFalse()
        ->and($coba('pemulihan-satu'))->toBeTrue()
        ->and($user->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1)
        ->and($coba('pemulihan-satu'))->toBeFalse()
        ->and($coba('pemulihan-dua'))->toBeTrue();
});

test('pesan gagal sama untuk email yang tidak ada dan password yang salah', function () {
    $browser = new PeramburUji($this);
    $browser->isiPassword(User::factory()->withRole()->withAppAuthentication()->create()->email, 'password-salah');
    $salah = $browser->galat(Login::class);
    $browser->isiPassword('tidak-ada@example.com', 'password-salah');

    expect($salah)->toBe(['data.email' => ['Kredensial yang diberikan tidak dapat ditemukan.']])
        ->and($browser->galat(Login::class))->toBe($salah);
});

test('login keenam dari satu IP dalam semenit ditolak walau password benar', function () {
    $user = User::factory()->withRole()->create();
    $browser = new PeramburUji($this);

    foreach (range(1, 5) as $ke) {
        $browser->isiPassword($user->email, 'password-salah');
    }
    $browser->isiPassword($user->email);
    $browser->buka('/admin')->assertRedirect('/admin/login');

    $this->travel(61)->seconds();
    $browser->isiPassword($user->email);
    $browser->buka('/admin')->assertRedirect(PeramburUji::PEMASANGAN);
});

test('kode keenam untuk satu akun dalam semenit ditolak dari IP mana pun', function (bool $pemulihan) {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('pemulihan-benar')]);
    $kirim = function (string $kode, string $ip) use ($user, $pemulihan): PeramburUji {
        $browser = new PeramburUji($this, $ip);
        $browser->isiPassword($user->email);
        $pemulihan ? $browser->isiKodePemulihan($kode) : $browser->isiKode($kode);

        return $browser;
    };

    foreach (range(1, 5) as $ke) {
        $kirim('salah', "198.51.100.{$ke}");
    }

    expect($kirim($pemulihan ? 'pemulihan-benar' : PeramburUji::kode($user), '198.51.100.6')->sudahMasuk())->toBeFalse();
    $this->travel(61)->seconds();
    expect($kirim($pemulihan ? 'pemulihan-benar' : PeramburUji::kode($user), '198.51.100.7')->sudahMasuk())->toBeTrue();
})->with(['kode aplikasi' => [false], 'recovery code' => [true]]);

test('perintah bawaan Filament membuat pengguna pertama, yang bisa masuk setelah ditunjuk', function () {
    $this->artisan('make:filament-user')
        ->expectsQuestion('Name', 'Siti Fiktif')
        ->expectsQuestion('Email address', 'siti.fiktif@example.com')
        ->expectsQuestion('Password', 'password-karangan')
        ->assertSuccessful();

    $browser = new PeramburUji($this);
    $browser->isiPassword('siti.fiktif@example.com', 'password-karangan');
    $browser->buka('/admin')->assertRedirect('/admin/login');

    $this->artisan('core:beri-system-admin', ['email' => 'siti.fiktif@example.com'])->assertSuccessful();
    $browser->isiPassword('siti.fiktif@example.com', 'password-karangan');
    $browser->buka('/admin')->assertRedirect(PeramburUji::PEMASANGAN);
});

test('halaman panel tidak memuat apa pun dari situs luar', function () {
    $pemasangan = new PeramburUji($this);
    $pemasangan->isiPassword(User::factory()->withRole()->create()->email);
    $panel = new PeramburUji($this)->masuk(User::factory()->withRole()->withAppAuthentication()->create());
    $html = array_map(fn (TestResponse $respons) => html_entity_decode($respons->assertOk()->getContent()), [
        'login' => new PeramburUji($this)->buka('/admin/login'),
        'pemasangan' => $pemasangan->buka(PeramburUji::PEMASANGAN),
        'dasbor' => $panel->buka('/admin'),
        'profil' => $panel->buka('/admin/profile'),
    ]);

    // Dari APP_URL, yang di .env.example memakai port.
    $asal = rtrim((string) config('app.url'), '/');

    foreach ($html as $halaman => $isi) {
        preg_match_all('~(?:src|href)="'.preg_quote($asal, '~').'(/(?:css|js|fonts)/[^"?]+)~', $isi, $aset);
        $berkas = array_map(public_path(...), array_unique($aset[1]));
        $css = array_filter($berkas, fn (string $jalur) => str_ends_with($jalur, '.css'));
        expect($css)->not->toBeEmpty()->and(array_filter($berkas, fn (string $jalur) => ! is_file($jalur)))->toBe([]);

        // Berkas CSS ikut dibaca, karena font dan gambar bisa dipanggil dari sana.
        $isi .= implode('', array_map(file_get_contents(...), $css));
        preg_match_all('~(?:\b(?:src|srcset|href|action)\s*=\s*["\']?|url\(\s*["\']?|@import\s+["\']?)((?:https?:)?//[^/"\'\s)]+)~i', $isi, $alamat);
        expect(array_diff($alamat[1], [$asal]))->toBe([], $halaman);
    }
});
