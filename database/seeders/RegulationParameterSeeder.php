<?php

namespace Database\Seeders;

use App\Modules\Core\Actions\ImportRegulationParameters;
use App\Modules\Core\Console\ImportRegulationParametersCommand;
use Illuminate\Database\Seeder;

class RegulationParameterSeeder extends Seeder
{
    /**
     * Exception dari impor sengaja dibiarkan lewat, supaya database tidak terlihat siap padahal
     * parameternya tidak ada.
     */
    public function run(?string $path = null): void
    {
        $path ??= database_path(ImportRegulationParametersCommand::DEFAULT_FILE);

        // Tautan yang putus dianggap ada: file_exists() bernilai false, tetapi impornya harus gagal.
        if (! file_exists($path) && ! is_link($path)) {
            // Kosong bila seeder tidak dijalankan lewat perintah artisan.
            $this->command?->warn("Parameter regulasi tidak diimpor: {$path} belum ada. Jalankan regulasi:impor setelah filenya ada.");

            return;
        }

        app(ImportRegulationParameters::class)->handle($path);
    }
}
