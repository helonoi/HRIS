<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Models\User;
use App\Modules\Organization\Events\AssignmentChanged;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Services\AssignmentVoider;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\ManagerChain;
use App\Modules\Organization\Services\TemporaryAssignments;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Memperpanjang atau mempercepat penugasan sementara, dengan memindahkan baris kembalinya. Internal modul Organization.
 */
final readonly class MoveTemporaryAssignmentEnd
{
    public function __construct(private AssignmentVoider $voider) {}

    /**
     * @param  EmployeeAssignment  $return  Baris kembali yang dilihat pengguna, bukan baris penugasannya. Yang sudah
     *                                      dipindahkan orang lain atau dibatalkan karena keluar jadi ketahuan.
     * @param  DateTimeInterface  $lastDay  Hari terakhir penugasan yang baru.
     *
     * @throws AssignmentRejected Barisnya sudah dibatalkan atau bukan baris kembali, atau tanggalnya tidak sah.
     * @throws MasterDataRejected Penugasannya diperpanjang di unit yang sudah nonaktif.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(EmployeeAssignment $return, DateTimeInterface $lastDay, User $recorder): void
    {
        $returnsOn = CarbonImmutable::parse(EffectiveDate::day($lastDay))->addDay();

        DB::transaction(function () use ($return, $returnsOn, $recorder): void {
            $voided = $this->voider->void($return);
            $rows = EmployeeAssignment::query()->where('employee_id', $voided->employee_id)->whereNull('voided_at')->orderBy('effective_from')->get();
            $temporary = $rows->last(fn (EmployeeAssignment $row): bool => $row->effective_from < $voided->effective_from);

            if ($temporary === null || ! TemporaryAssignments::isReturn($voided)) {
                throw new AssignmentRejected('Ini bukan akhir sebuah penugasan sementara, jadi tanggalnya tidak bisa dipindahkan di sini.');
            }

            if ($returnsOn->equalTo($voided->effective_from)) {
                throw new AssignmentRejected('Tanggal selesainya sama dengan yang sudah tercatat.');
            }

            TemporaryAssignments::requireRoom($temporary->effective_from, $rows->first(fn (EmployeeAssignment $row): bool => $row->effective_from > $voided->effective_from), $returnsOn);
            TemporaryAssignments::saveReturn($voided, $returnsOn, $recorder->id);

            // Hanya saat diperpanjang. Unit semula tidak diperiksa saat dipercepat, supaya cabang yang ditutup selama
            // penugasan tidak menahan karyawannya di sana.
            if ($returnsOn > $voided->effective_from) {
                $this->voider->recheck($voided);
            }

            ManagerChain::requireNoLoop($voided->employee_id);
            event(new AssignmentChanged($voided->employee_id, min($voided->effective_from, $returnsOn)));
        });
    }
}
