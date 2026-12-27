<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\LegalEntityPositionPolicy;
use Database\Factories\LegalEntityPositionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Penanda bahwa sebuah jabatan dipakai di sebuah badan hukum. Hanya dinonaktifkan, supaya riwayat
 * penempatan tetap sah, kecuali jabatannya dihapus. Hanya ditulis lewat MarkPosition, DeactivatePositionMark, dan
 * DeleteMasterData, bukan attach(), yang tidak tercatat di audit. Internal modul Organization.
 */
#[UseFactory(LegalEntityPositionFactory::class)]
#[UsePolicy(LegalEntityPositionPolicy::class)]
final class LegalEntityPosition extends Model implements Auditable
{
    /** @use HasFactory<LegalEntityPositionFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['legal_entity_id', 'position_id', 'is_active'];

    /** @return BelongsTo<LegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
