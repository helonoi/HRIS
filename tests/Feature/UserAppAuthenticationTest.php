<?php

// Rahasia dan kode pemulihan di sini karangan.

use App\Filament\InitialsAvatarProvider;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

test('rahasia login dua langkah terenkripsi di database', function () {
    $user = User::factory()->create();
    $user->saveAppAuthenticationSecret('RAHASIAFIKTIF234');
    $user->saveAppAuthenticationRecoveryCodes(['kode-fiktif-1', 'kode-fiktif-2']);

    $baris = DB::table('users')->find($user->id);

    expect(json_encode($baris))->not->toContain('RAHASIAFIKTIF', 'kode-fiktif')
        ->and(Crypt::decryptString($baris->app_authentication_secret))->toBe('RAHASIAFIKTIF234')
        ->and(json_decode(Crypt::decryptString($baris->app_authentication_recovery_codes)))->toBe(['kode-fiktif-1', 'kode-fiktif-2'])
        ->and($user->fresh()->getAppAuthenticationSecret())->toBe('RAHASIAFIKTIF234')
        ->and($user->fresh()->getAppAuthenticationRecoveryCodes())->toBe(['kode-fiktif-1', 'kode-fiktif-2']);
});

test('kolom rahasia tidak ikut di toArray() dan toJson()', function () {
    $user = User::factory()->withAppAuthentication()->create()->fresh();
    $rahasia = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'];

    // Semuanya terisi, supaya tesnya tidak lulus karena kolomnya memang kosong.
    expect(array_filter($user->getAttributes()))->toHaveKeys($rahasia)
        ->and(array_intersect($rahasia, array_keys($user->toArray())))->toBe([])
        ->and(array_intersect($rahasia, array_keys(json_decode($user->toJson(), true))))->toBe([])
        ->and($user->toArray())->toHaveKeys(['id', 'name', 'email']);
});

test('kolom rahasia tidak bisa diisi lewat mass assignment', function () {
    $user = new User(['name' => 'Siti Fiktif', 'app_authentication_secret' => 'X', 'app_authentication_recovery_codes' => ['X']]);

    expect(array_keys($user->getAttributes()))->toBe(['name']);
});

test('state factory dikenali Filament sebagai login dua langkah yang terpasang', function () {
    $filament = AppAuthentication::make();
    $user = User::factory()->withAppAuthentication()->create()->fresh();

    expect($filament->isEnabled($user))->toBeTrue()
        ->and($filament->getCurrentCode($user))->toMatch('/^\d{6}$/')
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(2)
        ->and(array_map(Hash::isHashed(...), $user->getAppAuthenticationRecoveryCodes()))->toBe([true, true])
        ->and($filament->isEnabled(User::factory()->create()))->toBeFalse();
});

test('Filament menerima penyedia avatar lokal', function () {
    app(PanelRegistry::class)->register(Panel::make()->id('uji')->default()->defaultAvatarProvider(InitialsAvatarProvider::class));

    $user = User::factory()->make(['name' => 'Siti Fiktif']);

    expect(Filament::getUserAvatarUrl($user))->toBe(new InitialsAvatarProvider()->get($user));
});

test('DatabaseSeeder tidak membuat pengguna', function () {
    // Folder yang tidak ada, supaya parameter regulasi yang asli tidak ikut diimpor.
    app()->useDatabasePath(sys_get_temp_dir().'/tidak-ada');
    $this->seed();

    expect(User::count())->toBe(0);
});
