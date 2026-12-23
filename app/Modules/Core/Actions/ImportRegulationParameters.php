<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Modules\Core\Exceptions\InvalidRegulationFile;
use App\Modules\Core\Exceptions\RegulationImportFailed;
use App\Modules\Core\Services\RegulationFileParser;
use App\Modules\Core\Services\RegulationRow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Mengganti seluruh isi tabel `regulation_parameters` dengan isi satu file. Internal modul Core. */
final readonly class ImportRegulationParameters
{
    /** PostgreSQL menerima paling banyak 65.535 parameter per query, dan satu baris memakai 16. */
    private const int ROWS_PER_INSERT = 1000;

    public function __construct(private RegulationFileParser $parser) {}

    /**
     * @throws InvalidRegulationFile File tidak terbaca atau isinya salah. Database belum disentuh.
     * @throws RegulationImportFailed Database menolak barisnya. Isi tabel kembali seperti semula.
     */
    public function handle(string $path): RegulationImportResult
    {
        // Dibaca sekali, supaya hash dan baris pasti berasal dari isi yang sama.
        $json = is_file($path) ? @file_get_contents($path) : false;

        if ($json === false) {
            throw new InvalidRegulationFile(["file tidak ada atau tidak bisa dibaca: {$path}"]);
        }

        $rows = $this->parser->parse($json);
        $hash = hash('sha256', $json);

        $this->replaceAll($rows, $hash);

        return new RegulationImportResult(
            rows: count($rows),
            codes: count(array_unique(array_map(fn (RegulationRow $row): string => $row->kode, $rows))),
            hash: $hash,
        );
    }

    /**
     * @param  non-empty-list<RegulationRow>  $rows
     */
    private function replaceAll(array $rows, string $hash): void
    {
        $importedAt = now();
        $records = array_map(fn (RegulationRow $row): array => [
            // Nama property RegulationRow sama dengan nama kolom.
            ...get_object_vars($row),
            'diverifikasi_oleh' => json_encode($row->diverifikasi_oleh, JSON_THROW_ON_ERROR),
            'diimpor_pada' => $importedAt,
            'hash_file' => $hash,
        ], $rows);

        DB::transaction(function () use ($records): void {
            // Impor lain menunggu di sini sampai transaksi ini selesai. Pembaca tidak terhalang.
            DB::statement('LOCK TABLE regulation_parameters IN SHARE ROW EXCLUSIVE MODE');

            // Bukan TRUNCATE, supaya pembaca tetap melihat isi lama sampai commit.
            DB::table('regulation_parameters')->delete();

            try {
                foreach (array_chunk($records, self::ROWS_PER_INSERT) as $chunk) {
                    DB::table('regulation_parameters')->insert($chunk);
                }
            } catch (QueryException $exception) {
                throw new RegulationImportFailed((string) $exception->getCode());
            }
        });
    }
}
