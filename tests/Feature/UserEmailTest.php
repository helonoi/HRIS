<?php

// Semua email dan password di sini karangan.

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PeramburUji;

test('email disimpan dengan huruf kecil dan tanpa spasi di tepinya', function (Closure $simpan) {
    $simpan(" \tSiti.Fiktif@Example.COM\r\n");

    expect(DB::table('users')->pluck('email')->all())->toBe(['siti.fiktif@example.com']);
})->with([
    'factory' => [fn (string $email) => User::factory()->create(['email' => $email])],
    'create()' => [fn (string $email) => User::create(['name' => 'Siti Fiktif', 'email' => $email, 'password' => 'password'])],
    'diubah' => [fn (string $email) => User::factory()->create()->forceFill(['email' => $email])->save()],
    'make:filament-user' => [fn (string $email) => test()->artisan('make:filament-user', ['--name' => 'Siti Fiktif', '--email' => $email, '--password' => 'password'])->assertSuccessful()->run()],
]);

test('huruf di luar ASCII tidak berubah menjadi alamat lain', function (string $email) {
    expect(User::factory()->create(['email' => $email])->fresh()->email)->toBe($email);
})->with([
    'tanda Kelvin, bukan huruf k' => ["budi\u{212A}@example.com"],
    'I bertitik Turki' => ["s\u{0130}ti@example.com"],
    'huruf beraksen' => ["\u{00C9}ka@example.com"],
    'spasi di tengah tidak dibuang' => ['si ti@example.com'],
]);

test('akun kedua dengan email yang hanya berbeda huruf besarnya ditolak', function () {
    User::factory()->create(['email' => 'siti.fiktif@example.com']);

    User::factory()->create(['email' => 'SITI.Fiktif@example.com ']);
})->throws(UniqueConstraintViolationException::class);

test('login berhasil dengan huruf besar atau spasi di email', function (string $email) {
    $user = User::factory()->withRole()->withAppAuthentication()->create(['email' => 'siti.fiktif@example.com']);
    $browser = new PeramburUji($this);
    $browser->isiPassword($email);
    $browser->isiKode(PeramburUji::kode($user));

    expect($browser->sudahMasuk())->toBeTrue();
})->with(['huruf besar' => ['SITI.Fiktif@Example.com'], 'spasi' => ["  siti.fiktif@example.com\t"]]);
