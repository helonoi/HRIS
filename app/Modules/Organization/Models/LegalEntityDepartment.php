<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\LegalEntityDepartmentPolicy;
use Database\Factories\LegalEntityDepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Penanda bahwa sebuah departemen dipakai di sebuah badan hukum. Hanya dinonaktifkan, supaya riwayat
 * penempatan tetap sah, kecuali departemennya dihapus. Hanya ditulis lewat MarkDepartment, DeactivateDepartmentMark, dan
 * DeleteMasterData, bukan attach(), yang tidak tercatat di audit. Internal modul Organization.
 */
#[UseFactory(LegalEntityDepartmentFactory::class)]
#[UsePolicy(LegalEntityDepartmentPolicy::class)]
final class LegalEntityDepartment extends Model implements Auditable
{
    /** @use HasFactory<LegalEntityDepartmentFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['legal_entity_id', 'department_id', 'is_active'];

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
