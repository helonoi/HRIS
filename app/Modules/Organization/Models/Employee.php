<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Models\User;
use App\Modules\Core\Casts\EncryptedColumn;
use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Contracts\HasEncryptedColumns;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Organization\Policies\EmployeePolicy;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Karyawan. Model jangkar: modul lain boleh membacanya, tetapi hanya modul Organization yang
 * menulisnya, lewat SaveEmployee. Nomor identitasnya terenkripsi, jadi dicari dengan whereEncrypted().
 *
 * `residence_permit_expires_on` sengaja tanpa cast: isinya teks `2027-01-31`, tanpa jam dan zona waktu.
 * `nationality` hanya kosong di karyawan yang tercatat sebelum kolomnya ada dan belum diubah sejak itu.
 *
 * @property ?string $nik Ditulis di sini, karena Larastan tidak mengenali kolom yang dibuat migrasi lewat perulangan.
 */
#[UseFactory(EmployeeFactory::class)]
#[UsePolicy(EmployeePolicy::class)]
final class Employee extends Model implements Auditable
{
    /** @use HasFactory<EmployeeFactory> */
    use AuditsSafely, HasEncryptedColumns, HasFactory;

    protected $hidden = ['nik', 'bpjs_health_number', 'bpjs_employment_number', 'passport_number', 'residence_permit_number', 'npwp_number'];

    /**
     * Tanpa nama, kewarganegaraan, dan masa izin tinggal: isi `audits` tidak bisa dihapus, jadi permintaan
     * hapus tidak akan bisa dipenuhi.
     *
     * @var list<string>
     */
    protected array $auditInclude = ['employee_number', 'user_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'nik' => EncryptedColumn::of(SensitiveValue::Nik),
            'bpjs_health_number' => EncryptedColumn::of(SensitiveValue::BpjsHealth),
            'bpjs_employment_number' => EncryptedColumn::of(SensitiveValue::BpjsEmployment),
            'passport_number' => EncryptedColumn::of(SensitiveValue::Passport),
            'residence_permit_number' => EncryptedColumn::of(SensitiveValue::ResidencePermit),
            'npwp_number' => EncryptedColumn::of(SensitiveValue::Npwp),
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
