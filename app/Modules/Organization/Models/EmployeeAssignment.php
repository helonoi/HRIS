<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Policies\EmployeeAssignmentPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Penempatan seorang karyawan mulai tanggal tertentu, sampai perubahan berikutnya. Tidak pernah diubah atau dihapus,
 * hanya dibatalkan satu kali lewat `voided_at`. Unit dan alasannya kosong untuk status keluar dan batal bergabung.
 * Internal modul Organization.
 *
 * @property AssignmentStatus $status
 * @property CarbonImmutable $effective_from
 */
#[UseFactory(EmployeeAssignmentFactory::class)]
#[UsePolicy(EmployeeAssignmentPolicy::class)]
final class EmployeeAssignment extends Model implements Auditable
{
    /** @use HasFactory<EmployeeAssignmentFactory> */
    use AuditsSafely, HasFactory;

    public const null UPDATED_AT = null;

    /**
     * Hanya id, tanggal, dan status, karena isi `audits` tidak bisa dihapus bila data karyawannya diminta dihapus.
     *
     * @var list<string>
     */
    protected array $auditInclude = [
        'employee_id', 'effective_from', 'status', 'legal_entity_id', 'branch_id', 'department_id', 'position_id',
        'manager_id', 'reason_id', 'original_position_id', 'recorder_id', 'voided_at',
    ];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            // Dengan format, supaya yang tersimpan, tercatat di audit, dan dikirim hanya tanggalnya, tanpa jam dan zona.
            'effective_from' => 'immutable_date:Y-m-d',
            'status' => AssignmentStatus::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
