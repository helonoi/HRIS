<?php

// Semua pengguna, password, dan kode di sini karangan.

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->user = User::factory()->withRole()->withAppAuthentication()->create(['name' => 'Siti Fiktif', 'email' => 'siti.fiktif@example.com']);
    $this->browser = new PeramburUji($this)->masuk($this->user);
    $this->halaman = $this->browser->buka('/admin/profile');
});

function simpanProfilUji(array $isian): void
{
    test()->browser->panggil(EditProfile::class, 'save', array_combine(
        array_map(fn (string $nama) => "data.{$nama}", array_keys($isian)),
        $isian,
    ))->assertOk();
}

test('halaman profil tertutup tanpa login atau tanpa login dua langkah', function () {
    new PeramburUji($this)->buka('/admin/profile')->assertRedirect('/admin/login');

    $this->user->saveAppAuthenticationSecret(null);
    $this->browser->panggil(EditProfile::class, 'save')->assertRedirect(PeramburUji::PEMASANGAN);
    $this->browser->buka('/admin/profile')->assertRedirect(PeramburUji::PEMASANGAN);
});

test('password berganti dengan password lama, dan browser lain ikut keluar', function () {
    $lain = new PeramburUji($this, '198.51.100.7')->masuk($this->user, langkah: 1);
    $isian = ['password' => 'password-baru', 'passwordConfirmation' => 'password-baru', 'currentPassword' => 'password'];
    simpanProfilUji($isian);

    expect($this->browser->galat(EditProfile::class))->toBe([])
        ->and(Hash::check('password-baru', $this->user->fresh()->password))->toBeTrue()
        ->and($this->browser->sudahMasuk())->toBeTrue()
        ->and($lain->sudahMasuk())->toBeFalse();
});

test('password tidak berganti', function (array $isian, string $kolom, string $pesan) {
    simpanProfilUji(['password' => 'password-baru', 'passwordConfirmation' => 'password-baru', 'currentPassword' => 'password', ...$isian]);

    expect($this->browser->galat(EditProfile::class))->toBe(["data.{$kolom}" => [$pesan]])
        ->and(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
})->with([
    'password lama salah' => [['currentPassword' => 'salah'], 'currentPassword', 'Kata sandi salah.'],
    'password lama kosong' => [['currentPassword' => null], 'currentPassword', 'Kata sandi saat ini wajib diisi.'],
    'konfirmasi berbeda' => [['passwordConfirmation' => 'password-lain'], 'password', 'Kata sandi harus sama dengan konfirmasi kata sandi.'],
    'terlalu pendek' => [['password' => 'pendek', 'passwordConfirmation' => 'pendek'], 'password', 'Kata sandi minimal 8 karakter.'],
]);

test('nama dan email tidak ada di profil dan tidak berubah bila dikirim paksa', function () {
    $this->halaman->assertOk()->assertSee('data.password', false)->assertDontSee('"data.name"', false)->assertDontSee('"data.email"', false);

    simpanProfilUji(['name' => 'Nama Lain', 'email' => 'lain@example.com', 'password' => 'password-baru', 'passwordConfirmation' => 'password-baru', 'currentPassword' => 'password']);

    // Passwordnya berganti, jadi penyimpanannya benar-benar berjalan.
    expect(Hash::check('password-baru', $this->user->fresh()->password))->toBeTrue()
        ->and($this->user->fresh()->getAttributes())->toMatchArray(['name' => 'Siti Fiktif', 'email' => 'siti.fiktif@example.com']);
});

test('recovery code baru menggantikan yang lama', function () {
    $lama = $this->user->getAppAuthenticationRecoveryCodes();
    $tombol = 'regenerateAppAuthenticationRecoveryCodes';

    $this->browser->jalankanTombol(EditProfile::class, $tombol, ['password' => 'salah', 'code' => null]);
    expect($this->user->fresh()->getAppAuthenticationRecoveryCodes())->toBe($lama);

    $this->browser->buka('/admin/profile');
    $this->browser->jalankanTombol(EditProfile::class, $tombol, ['password' => 'password', 'code' => PeramburUji::kode($this->user, 1)]);
    $baru = $this->user->fresh()->getAppAuthenticationRecoveryCodes();
    expect($baru)->toHaveCount(8)->and(array_intersect($baru, $lama))->toBe([]);
});

test('mematikan login dua langkah sendiri berakhir di halaman pemasangan', function () {
    $this->browser->jalankanTombol(EditProfile::class, 'disableAppAuthentication', ['password' => 'password', 'code' => PeramburUji::kode($this->user, 1)]);

    expect($this->user->fresh()->getAppAuthenticationSecret())->toBeNull();
    $this->browser->buka('/admin')->assertRedirect(PeramburUji::PEMASANGAN);
    $this->browser->buka('/admin/profile')->assertRedirect(PeramburUji::PEMASANGAN);
});

test('kolom kosong di halaman login dijelaskan dalam bahasa Indonesia', function () {
    $browser = new PeramburUji($this);
    $browser->isiPassword('', '');

    expect($browser->galat(Login::class))->toBe([
        'data.email' => ['Alamat email wajib diisi.'],
        'data.password' => ['Kata sandi wajib diisi.'],
    ]);
});
