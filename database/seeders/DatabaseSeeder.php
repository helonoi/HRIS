<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Paling awal, supaya file yang rusak menghentikan seeder sebelum ada data lain yang tersimpan.
        $this->call(RegulationParameterSeeder::class);
    }
}
