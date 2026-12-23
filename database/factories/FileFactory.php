<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Models\File;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Hanya barisnya; tidak ada berkas yang ditulis ke disk, dan kuncinya bukan kunci sungguhan.
 *
 * @extends Factory<File>
 */
class FileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_type' => User::class,
            'type' => FileType::Pdf,
            'size' => fake()->numberBetween(1, 1_000_000),
            'wrapped_key' => 'kunci-fiktif',
            'uploader_id' => fake()->numberBetween(1, 1_000_000),
            'expires_at' => null,
        ];
    }
}
