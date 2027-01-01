<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\PositionPolicy;
use Database\Factories\PositionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Contracts\Auditable;

/** Jabatan, satu daftar untuk semua badan hukum. Hanya ditulis lewat CreatePosition, SavePosition, SwitchMasterData, dan DeleteMasterData. Internal modul Organization. */
#[UseFactory(PositionFactory::class)]
#[UsePolicy(PositionPolicy::class)]
final class Position extends Model implements Auditable
{
    /** @use HasFactory<PositionFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['name', 'is_active'];

    /** @return BelongsToMany<LegalEntity, $this> Yang memakainya sekarang. Hanya untuk dibaca; mengubahnya lewat ChangeLegalEntityMarks, karena attach() tidak tercatat di audit. */
    public function legalEntities(): BelongsToMany
    {
        return $this->belongsToMany(LegalEntity::class, 'legal_entity_positions')->wherePivot('is_active', true)->orderBy('name');
    }

    /** @return HasMany<PositionGrade, $this> Riwayat golongannya, termasuk yang dibatalkan. Hanya untuk dibaca. */
    public function grades(): HasMany
    {
        return $this->hasMany(PositionGrade::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
