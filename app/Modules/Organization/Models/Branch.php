<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Policies\BranchPolicy;
use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Cabang milik satu badan hukum. Model jangkar: modul lain boleh membacanya, tetapi hanya modul
 * Organization yang menulisnya, lewat SaveBranch, SwitchMasterData, dan DeleteMasterData.
 *
 * @property BranchTimeZone $time_zone
 */
#[UseFactory(BranchFactory::class)]
#[UsePolicy(BranchPolicy::class)]
final class Branch extends Model implements Auditable
{
    /** @use HasFactory<BranchFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['legal_entity_id', 'name', 'time_zone', 'is_active'];

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['time_zone' => BranchTimeZone::class, 'is_active' => 'boolean'];
    }
}
