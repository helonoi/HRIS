<?php

declare(strict_types=1);

namespace App\Modules\Core\Models;

use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Core\Enums\HoldReason;
use App\Modules\Core\Policies\RetentionHoldPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\RetentionHoldFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Data seorang karyawan yang tidak boleh dihapus dulu. `data_type` kosong berarti semua jenis data. Barisnya hanya bisa
 * dilepas satu kali, selain itu ditolak trigger. Internal modul Core.
 *
 * @property HoldReason $reason
 * @property CarbonImmutable|null $released_at
 */
#[UseFactory(RetentionHoldFactory::class)]
#[UsePolicy(RetentionHoldPolicy::class)]
final class RetentionHold extends Model implements Auditable
{
    /** @use HasFactory<RetentionHoldFactory> */
    use AuditsSafely, HasEncryptedColumns, HasFactory;

    public const null UPDATED_AT = null;

    protected $hidden = ['case_number'];

    /** @var list<string> */
    protected array $auditInclude = ['employee_id', 'data_type', 'reason', 'placer_id', 'releaser_id', 'released_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason' => HoldReason::class,
            'case_number' => EncryptedColumn::of(SensitiveValue::CaseNumber),
            'released_at' => 'immutable_datetime',
        ];
    }

    /**
     * Dilewati setiap UPDATE dari sebuah model, juga saveQuietly() dan increment(). Trigger harus meloloskan nomor yang
     * ditulis ulang untuk ganti kunci, jadi nomor yang diganti hanya bisa dikenali di sini.
     */
    protected function setKeysForSaveQuery($query)
    {
        if ($this->isDirty('case_number')) {
            throw new LogicException('Nomor perkara tidak bisa diubah setelah disimpan. Lepas penahanannya, lalu pasang yang baru.');
        }

        parent::setKeysForSaveQuery($query);

        return $query;
    }
}
