<?php

declare(strict_types=1);

namespace App\Modules\Core\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SensitiveParameter;

/**
 * Dipasang otomatis oleh trait HasEncryptedColumns. EncryptedColumn mengisi kolomnya tanpa lewat sini,
 * jadi setiap pengisian yang sampai ke sini berasal dari luar. Karena bukan cast bawaan Laravel, audit
 * juga menganggap kolomnya sensitif.
 */
final class BlindIndexColumn implements CastsInboundAttributes
{
    public function set(Model $model, string $key, #[SensitiveParameter] mixed $value, #[SensitiveParameter] array $attributes): never
    {
        throw new LogicException("Kolom {$key} tidak bisa diisi langsung, karena dihitung dari kolom terenkripsinya.");
    }
}
