<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Policies\TaxIdentityRecordPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TaxIdentityRecordFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Status identitas pajak seorang karyawan mulai tanggal tertentu, sampai catatan berikutnya. Tidak pernah diubah atau
 * dihapus, hanya dibatalkan satu kali lewat `voided_at`. `checked_on` adalah hari HR melihat buktinya. Buktinya sendiri
 * tidak disimpan, karena memuat NIK atau NPWP. Internal modul Payroll.
 *
 * @property TaxIdentityStatus $status
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable $checked_on
 */
#[UseFactory(TaxIdentityRecordFactory::class)]
#[UsePolicy(TaxIdentityRecordPolicy::class)]
final class TaxIdentityRecord extends Model implements Auditable
{
    /** @use HasFactory<TaxIdentityRecordFactory> */
    use AuditsSafely, HasFactory;

    public const null UPDATED_AT = null;

    /**
     * Hanya id, tanggal, dan status, karena isi `audits` tidak bisa dihapus bila data karyawannya diminta dihapus.
     *
     * @var list<string>
     */
    protected array $auditInclude = ['employee_id', 'effective_from', 'status', 'checked_on', 'recorder_id', 'voided_at'];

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
            'checked_on' => 'immutable_date:Y-m-d',
            'status' => TaxIdentityStatus::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
