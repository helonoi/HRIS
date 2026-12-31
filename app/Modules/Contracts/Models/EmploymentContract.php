<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Models;

use App\Modules\Contracts\Enums\ContractType;
use App\Modules\Contracts\Policies\EmploymentContractPolicy;
use App\Modules\Core\Contracts\AuditsSafely;
use Carbon\CarbonImmutable;
use Database\Factories\EmploymentContractFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Kontrak kerja seorang karyawan. `ends_on` adalah tanggal berakhir yang tertulis di kontrak, dan `ended_on` hari terakhir
 * yang sebenarnya bila berhenti lebih awal. Internal modul Contracts.
 *
 * @property ContractType $type
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $probation_ends_on
 * @property CarbonImmutable|null $ended_on
 * @property CarbonImmutable|null $voided_at
 */
#[UseFactory(EmploymentContractFactory::class)]
#[UsePolicy(EmploymentContractPolicy::class)]
final class EmploymentContract extends Model implements Auditable
{
    /** @use HasFactory<EmploymentContractFactory> */
    use AuditsSafely, HasFactory;

    public const null UPDATED_AT = null;

    /**
     * Hanya id, jenis, dan tanggal, karena isi `audits` tidak bisa dihapus bila data karyawannya diminta dihapus.
     *
     * @var list<string>
     */
    protected array $auditInclude = [
        'employee_id', 'legal_entity_id', 'type', 'starts_on', 'ends_on', 'probation_ends_on', 'ended_on', 'recorder_id', 'voided_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        // Dengan format, supaya yang tersimpan, tercatat di audit, dan dikirim hanya tanggalnya, tanpa jam dan zona.
        return [
            'type' => ContractType::class,
            ...array_fill_keys(['starts_on', 'ends_on', 'probation_ends_on', 'ended_on'], 'immutable_date:Y-m-d'),
            'voided_at' => 'immutable_datetime',
        ];
    }
}
