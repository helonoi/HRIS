<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Actions\ImportRegulationParameters;
use App\Modules\Core\Exceptions\InvalidRegulationFile;
use App\Modules\Core\Exceptions\RegulationImportFailed;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Didaftarkan di routes/console.php, karena Laravel tidak mencari perintah di folder modul. */
final class ImportRegulationParametersCommand extends Command
{
    /** File bawaan, relatif terhadap folder database. Dipakai juga oleh RegulationParameterSeeder. */
    public const string DEFAULT_FILE = 'data/regulasi/parameter_regulasi.json';

    protected $signature = 'regulasi:impor
                            {--file= : File data yang diimpor, bawaannya database/data/regulasi/parameter_regulasi.json}';

    protected $description = 'Mengganti seluruh parameter regulasi di database dengan isi file data';

    public function handle(ImportRegulationParameters $import): int
    {
        // File bawaan hanya dipakai bila opsinya tidak ditulis. "--file=" dan "--file" tanpa nilai ditolak,
        // karena bisa berasal dari variabel yang kosong di skrip deploy.
        $path = $this->input->hasParameterOption('--file')
            ? (string) $this->option('file')
            : database_path(self::DEFAULT_FILE);

        try {
            $result = $import->handle($path);
        } catch (InvalidRegulationFile|RegulationImportFailed $exception) {
            // Mentah, bukan lewat error(): pesannya memuat isi file, misalnya kode, yang bisa mirip tag
            // konsol seperti <error>. Escape tidak cukup, karena laravel/pao memformat teksnya dua kali.
            $this->output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        $this->info("Parameter regulasi diimpor: {$result->rows} baris, {$result->codes} kode.");
        $this->line("Hash file (SHA-256): {$result->hash}");

        return self::SUCCESS;
    }
}
