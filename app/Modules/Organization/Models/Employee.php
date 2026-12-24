<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Models\User;
use App\Modules\Core\Contracts\AuditsSafely;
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
 * menulisnya, lewat SaveEmployee.
 */
#[UseFactory(EmployeeFactory::class)]
#[UsePolicy(EmployeePolicy::class)]
final class Employee extends Model implements Auditable
{
    /** @use HasFactory<EmployeeFactory> */
    use AuditsSafely, HasFactory;

    /** @var list<string> Tanpa nama: isi `audits` tidak bisa dihapus, jadi permintaan hapus tidak akan bisa dipenuhi. */
    protected array $auditInclude = ['employee_number', 'user_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
