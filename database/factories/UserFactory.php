<?php

namespace Database\Factories;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /** Pengguna yang boleh masuk panel. Perannya tanpa izin apa pun, dan pemberiannya tidak tercatat di `audits`. */
    public function withRole(string $name = 'Peran Fiktif'): static
    {
        return $this->afterCreating(fn (User $user) => $user->assignRole(Role::findOrCreate($name)));
    }

    /** Akun yang sudah ditutup, jadi tidak bisa login. */
    public function closed(): static
    {
        return $this->state(fn (array $attributes) => ['closed_at' => now()]);
    }

    /** Pengguna yang sudah memasang login dua langkah. Kode pemulihan disimpan sebagai hash, sama seperti Filament. */
    public function withAppAuthentication(): static
    {
        return $this->state(fn (array $attributes) => [
            'app_authentication_secret' => AppAuthentication::make()->generateSecret(),
            'app_authentication_recovery_codes' => [Hash::make(Str::random(10)), Hash::make(Str::random(10))],
        ]);
    }
}
