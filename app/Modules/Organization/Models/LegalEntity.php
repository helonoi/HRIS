<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\LegalEntityPolicy;
use Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Badan hukum. Model jangkar: modul lain boleh membacanya, tetapi hanya modul Organization yang
 * menulisnya, lewat SaveLegalEntity, SwitchMasterData, dan DeleteMasterData.
 */
#[UseFactory(LegalEntityFactory::class)]
#[UsePolicy(LegalEntityPolicy::class)]
final class LegalEntity extends Model implements Auditable
{
    /** @use HasFactory<LegalEntityFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['name', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
