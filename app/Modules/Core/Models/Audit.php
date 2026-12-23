<?php

declare(strict_types=1);

namespace App\Modules\Core\Models;

use App\Modules\Core\Policies\AuditPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use LogicException;
use OwenIt\Auditing\Models\Audit as PackageAudit;

/** Satu catatan audit. Hanya ditulis AuditWriter. Internal modul Core. */
#[UsePolicy(AuditPolicy::class)]
final class Audit extends PackageAudit
{
    /** Dilewati setiap INSERT dari sebuah model, termasuk dari driver bawaan paket yang tidak menyamarkan nilai. */
    protected function getAttributesForInsert(): never
    {
        throw new LogicException('Catatan audit hanya ditulis lewat AuditWriter.');
    }

    /** Dilewati setiap UPDATE dan DELETE dari sebuah model. Lewat query builder ditolak trigger di database. */
    protected function setKeysForSaveQuery($query): never
    {
        throw new LogicException('Catatan audit tidak bisa diubah atau dihapus.');
    }
}
