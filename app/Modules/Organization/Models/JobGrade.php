<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\JobGradePolicy;
use Database\Factories\JobGradeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/** Golongan, dengan urutan: `rank` yang lebih besar berarti lebih tinggi. Hanya ditulis lewat SaveJobGrade, SwitchMasterData, dan DeleteMasterData. Internal modul Organization. */
#[UseFactory(JobGradeFactory::class)]
#[UsePolicy(JobGradePolicy::class)]
final class JobGrade extends Model implements Auditable
{
    /** @use HasFactory<JobGradeFactory> */
    use AuditsSafely, HasFactory;

    protected $attributes = ['is_active' => true];

    /** @var list<string> */
    protected array $auditInclude = ['name', 'rank', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
