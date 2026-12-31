<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\DepartmentPolicy;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use OwenIt\Auditing\Contracts\Auditable;

/** Departemen, satu daftar untuk semua badan hukum. Hanya ditulis lewat SaveDepartment, SwitchMasterData, dan DeleteMasterData. Internal modul Organization. */
#[UseFactory(DepartmentFactory::class)]
#[UsePolicy(DepartmentPolicy::class)]
final class Department extends Model implements Auditable
{
    /** @use HasFactory<DepartmentFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['name', 'is_active'];

    /** @return BelongsToMany<LegalEntity, $this> Yang memakainya sekarang. Hanya untuk dibaca; mengubahnya lewat ChangeLegalEntityMarks, karena attach() tidak tercatat di audit. */
    public function legalEntities(): BelongsToMany
    {
        return $this->belongsToMany(LegalEntity::class, 'legal_entity_departments')->wherePivot('is_active', true)->orderBy('name');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
