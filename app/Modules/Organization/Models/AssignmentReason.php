<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Policies\AssignmentReasonPolicy;
use Database\Factories\AssignmentReasonFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Alasan perubahan penempatan. Yang punya kode adalah alasan bawaan, dibuat migrasi. Hanya ditulis lewat
 * SaveAssignmentReason, SwitchAssignmentReason, dan DeleteAssignmentReason. Internal modul Organization.
 *
 * @property AssignmentReasonCode|null $code
 */
#[UseFactory(AssignmentReasonFactory::class)]
#[UsePolicy(AssignmentReasonPolicy::class)]
final class AssignmentReason extends Model implements Auditable
{
    /** @use HasFactory<AssignmentReasonFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['name', 'code', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['code' => AssignmentReasonCode::class, 'is_active' => 'boolean'];
    }
}
