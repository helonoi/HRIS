<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Models\File;
use Illuminate\Database\Query\Builder;
use SensitiveParameter;

/**
 * Membungkus ulang kunci semua berkas dengan FILES_KEY yang sekarang. Internal modul Core.
 *
 * Isi berkas di disk tidak dibaca dan tidak ditulis. Tiap baris disimpan sendiri-sendiri, jadi aman
 * dihentikan kapan saja, dan putaran berikutnya melanjutkan sisanya.
 */
final readonly class FileKeyRewrapper
{
    private const int CHUNK_ROWS = 500;

    public function __construct(private FileKeys $keys) {}

    /**
     * @return array{rewrapped: int, current: int, failed: list<int>} `failed` berisi id berkasnya.
     *
     * @throws FileCipherFailed Kunci di config salah. Belum ada yang diubah.
     */
    public function rewrapAll(): array
    {
        $this->keys->check();
        $result = ['rewrapped' => 0, 'current' => 0, 'failed' => []];

        foreach ($this->files()->whereNotNull('wrapped_key')->select(['id', 'wrapped_key'])->lazyById(self::CHUNK_ROWS) as $file) {
            try {
                $outcome = $this->rewrap($file->id, $file->wrapped_key);
            } catch (FileCipherFailed) {
                $result['failed'][] = $file->id;

                continue;
            }

            if ($outcome !== null) {
                $result[$outcome]++;
            }
        }

        return $result;
    }

    /** @return 'rewrapped'|'current'|null null bila berkasnya dihapus di tengah jalan. */
    private function rewrap(int $id, #[SensitiveParameter] ?string $wrappedKey): ?string
    {
        while ($wrappedKey !== null) {
            $rewrapped = $this->keys->rewrap($wrappedKey);

            if ($rewrapped === null) {
                return 'current';
            }

            // Hanya bila nilainya masih yang tadi dibaca, supaya kunci yang baru dikosongkan tidak hidup lagi.
            if ($this->files()->where('id', $id)->where('wrapped_key', $wrappedKey)->update(['wrapped_key' => $rewrapped]) === 1) {
                return 'rewrapped';
            }

            // Barisnya berubah di antaranya, jadi yang diperiksa berikutnya nilai yang sekarang.
            $wrappedKey = $this->files()->where('id', $id)->value('wrapped_key');
        }

        return null;
    }

    /** Termasuk yang terhapus lunak dan kedaluwarsa. Lewat query builder, supaya updated_at tidak berubah. */
    private function files(): Builder
    {
        return File::withTrashed()->toBase();
    }
}
