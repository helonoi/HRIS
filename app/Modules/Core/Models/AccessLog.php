<?php

declare(strict_types=1);

namespace App\Modules\Core\Models;

use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Policies\AccessLogPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Hanya bisa ditambah, lewat AccessLogger. Internal modul Core. */
#[UsePolicy(AccessLogPolicy::class)]
final class AccessLog extends Model
{
    public const null UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['action' => AccessAction::class];
    }

    /**
     * Dilewati setiap UPDATE dan DELETE dari sebuah model, termasuk varian "quietly" yang mematikan
     * event. Perintah lewat query builder tidak lewat sini dan ditolak trigger di database.
     */
    protected function setKeysForSaveQuery($query): never
    {
        throw new LogicException('Catatan akses tidak bisa diubah atau dihapus.');
    }
}
