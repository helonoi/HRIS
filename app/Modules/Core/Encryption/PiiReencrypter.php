<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Mengenkripsi ulang semua nilai dengan PII_KEY yang sekarang. Index tidak berubah. Internal modul Core.
 *
 * Tiap nilai disimpan sendiri-sendiri, jadi aman dihentikan kapan saja, dan putaran berikutnya melanjutkan
 * sisanya. Lewat query builder, supaya updated_at dan audits tidak berubah.
 */
final readonly class PiiReencrypter
{
    private const int CHUNK_ROWS = 500;

    public function __construct(private EncryptedModels $models, private PiiCipher $cipher) {}

    public function reencryptAll(): PiiColumnReport
    {
        $models = $this->models->all();
        $report = new PiiColumnReport($models, ['dienkripsi ulang', 'sudah memakai PII_KEY yang sekarang', 'tidak terbuka', 'ditolak database']);

        foreach ($models as [$model, $columns]) {
            [$table, $key] = [$model->getTable(), $model->getKeyName()];

            // Bukan query milik model, supaya baris yang terhapus lunak atau tersaring global scope ikut diproses.
            foreach (DB::table($table)->select([$key, ...$columns])->lazyById(self::CHUNK_ROWS, $key) as $row) {
                foreach ($columns as $column) {
                    $outcome = $this->reencrypt($table, $key, $row->{$key}, $column, $row->{$column});

                    match ($outcome) {
                        null => null,
                        'tidak terbuka', 'ditolak database' => $report->fail($table, $column, $outcome, $row->{$key}),
                        default => $report->add($table, $column, $outcome),
                    };
                }
            }
        }

        return $report;
    }

    /** Null berarti nilainya kosong, atau barisnya dihapus di tengah jalan. */
    private function reencrypt(string $table, string $key, int|string $id, string $column, #[SensitiveParameter] ?string $stored): ?string
    {
        while ($stored !== null) {
            try {
                $value = $this->cipher->decrypt($stored);
            } catch (PiiDecryptionFailed) {
                return 'tidak terbuka';
            }

            if ($this->cipher->usesCurrentKey($stored)) {
                return 'sudah memakai PII_KEY yang sekarang';
            }

            try {
                // Hanya bila nilainya masih yang tadi dibaca, supaya perubahan pengguna tidak tertimpa. Dengan transaksi
                // sendiri, supaya penolakan tidak membatalkan nilai lain bila dipanggil dari dalam transaksi.
                $updated = DB::transaction(fn (): int => DB::table($table)->where($key, $id)->where($column, $stored)
                    ->update([$column => $this->cipher->encrypt($value)]));
            } catch (QueryException) {
                return 'ditolak database';
            }

            if ($updated === 1) {
                return 'dienkripsi ulang';
            }

            $latest = DB::table($table)->where($key, $id)->value($column);

            // Trigger bisa membatalkan perubahan tanpa galat. Tanpa ini, perintahnya tidak pernah selesai.
            if ($latest === $stored) {
                return 'ditolak database';
            }

            $stored = $latest;
        }

        return null;
    }
}
