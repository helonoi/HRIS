<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Actions;

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use App\Modules\Payroll\Enums\TaxIdentityStatus;
use App\Modules\Payroll\Exceptions\TaxIdentityRejected;
use App\Modules\Payroll\Models\TaxIdentityRecord;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Memperbaiki salah input: membatalkan catatan yang salah, lalu menambah penggantinya. Internal modul Payroll. */
final readonly class CorrectTaxIdentity
{
    public function __construct(private RecordTaxIdentity $recordTaxIdentity) {}

    /**
     * @param  DateTimeInterface  $today  Diteruskan ke RecordTaxIdentity. Catatan yang dikoreksi tidak dihitung sebagai pengganti status barunya.
     * @return TaxIdentityRecord Catatan penggantinya. $wrong bisa sudah basi, jadi dibaca ulang dan tidak ikut diubah.
     *
     * @throws TaxIdentityRejected Catatan ini sudah dibatalkan, atau penggantinya ditolak RecordTaxIdentity.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(TaxIdentityRecord $wrong, TaxIdentityStatus $status, DateTimeInterface $effectiveFrom, DateTimeInterface $checkedOn, User $recorder, DateTimeInterface $today): TaxIdentityRecord
    {
        return DB::transaction(function () use ($wrong, $status, $effectiveFrom, $checkedOn, $recorder, $today): TaxIdentityRecord {
            // Karyawannya yang dikunci, bukan barisnya, supaya dua koreksi yang bertukar tanggal tidak saling menunggu.
            $employee = Employee::query()->lock('for no key update')->findOrFail($wrong->employee_id, ['id']);
            // Pemiliknya ikut dicocokkan, supaya penggantinya tidak tercatat untuk orang lain bila $wrong keliru.
            $current = TaxIdentityRecord::query()->where('employee_id', $employee->id)->findOrFail($wrong->id);

            if ($current->voided_at !== null) {
                throw new TaxIdentityRejected('Catatan ini sudah dikoreksi orang lain. Muat ulang halaman, lalu periksa lagi.');
            }

            $current->setAttribute('voided_at', now());
            $current->save();

            return $this->recordTaxIdentity->handle($employee, $status, $effectiveFrom, $checkedOn, $recorder, $today);
        });
    }
}
