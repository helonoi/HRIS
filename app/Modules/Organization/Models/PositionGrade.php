<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Policies\PositionGradePolicy;
use Database\Factories\PositionGradeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Golongan sebuah jabatan mulai tanggal tertentu, sampai perubahan berikutnya. Tidak pernah diubah,
 * hanya dibatalkan satu kali lewat `voided_at`, dan hanya dihapus bersama jabatannya. Hanya ditulis lewat
 * SetPositionGrade, CorrectPositionGrade, dan DeleteMasterData. Internal modul Organization.
 */
#[UseFactory(PositionGradeFactory::class)]
#[UsePolicy(PositionGradePolicy::class)]
final class PositionGrade extends Model implements Auditable
{
    /** @use HasFactory<PositionGradeFactory> */
    use AuditsSafely, HasFactory;

    public const null UPDATED_AT = null;

    /** @var list<string> */
    protected array $auditInclude = ['position_id', 'job_grade_id', 'effective_from', 'voided_at'];

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** @return BelongsTo<JobGrade, $this> */
    public function jobGrade(): BelongsTo
    {
        return $this->belongsTo(JobGrade::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        // Dengan format, supaya yang tersimpan, tercatat di audit, dan dikirim hanya tanggalnya, tanpa jam dan zona.
        return ['effective_from' => 'immutable_date:Y-m-d', 'voided_at' => 'immutable_datetime'];
    }
}
