<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Actions;

use App\Models\User;
use App\Modules\Contracts\Enums\ContractType;
use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Mencatat kontrak kerja baru. Semua aturannya dijaga database, dan di sini hanya diberi pesan yang bisa dibaca pengguna.
 * Hak aksesnya diperiksa pemanggil. Internal modul Contracts.
 */
final readonly class SaveEmploymentContract
{
    /**
     * @param  DateTimeInterface|null  $endsOn  Hari terakhir menurut perjanjiannya. Wajib untuk PKWT, dan null untuk PKWTT.
     * @param  DateTimeInterface|null  $probationEndsOn  Hari terakhir masa percobaan. Hanya untuk PKWTT.
     *
     * @throws ContractRejected Tanggalnya tidak sah, atau tumpang tindih dengan kontrak lain karyawan ini.
     * @throws InvalidArgumentException Salah satu tanggalnya membawa jam selain 00:00:00.
     */
    public function handle(Employee $employee, LegalEntity $legalEntity, ContractType $type, DateTimeInterface $startsOn, ?DateTimeInterface $endsOn, ?DateTimeInterface $probationEndsOn, User $recorder): EmploymentContract
    {
        $start = self::day($startsOn);
        $end = $endsOn === null ? null : self::day($endsOn);
        $probationEnd = $probationEndsOn === null ? null : self::day($probationEndsOn);

        $problem = match (true) {
            $type === ContractType::FixedTerm && $end === null => 'PKWT wajib punya tanggal berakhir.',
            $type === ContractType::Permanent && $end !== null => 'PKWTT tidak punya tanggal berakhir. Kosongkan tanggalnya, atau pilih PKWT.',
            $type === ContractType::FixedTerm && $probationEnd !== null => 'PKWT tidak boleh punya masa percobaan. Kosongkan tanggalnya, atau pilih PKWTT.',
            $end !== null && $end < $start => 'Tanggal berakhir tidak boleh sebelum tanggal mulai.',
            $probationEnd !== null && $probationEnd < $start => 'Masa percobaan tidak boleh berakhir sebelum tanggal mulai.',
            default => null,
        };

        if ($problem !== null) {
            throw new ContractRejected($problem);
        }

        try {
            return DB::transaction(function () use ($employee, $legalEntity, $type, $start, $end, $probationEnd, $recorder): EmploymentContract {
                // Dua kontrak yang ditambah bersamaan bisa saling menunggu di constraint-nya, jadi antre di karyawannya dulu.
                Employee::query()->whereKey($employee->id)->lock('for no key update')->value('id');

                return EmploymentContract::query()->forceCreate([
                    'employee_id' => $employee->id, 'legal_entity_id' => $legalEntity->id, 'type' => $type,
                    'starts_on' => $start, 'ends_on' => $end, 'probation_ends_on' => $probationEnd, 'recorder_id' => $recorder->id,
                ]);
            });
        } catch (QueryException $exception) {
            throw $exception->getCode() === '23P01' && str_contains($exception->getMessage(), 'constraint "employment_contracts_no_overlap"')
                ? new ContractRejected('Karyawan ini sudah punya kontrak di rentang tanggal itu. Kontrak baru paling cepat mulai sehari setelah kontrak lama berakhir, dan harus berakhir sebelum kontrak berikutnya mulai.')
                : $exception;
        }
    }

    /** Tanggal yang tertulis di objek, tanpa konversi zona waktu. Jam lain berarti tanggalnya mungkin sudah bergeser hari. */
    private static function day(DateTimeInterface $date): string
    {
        return $date->format('H:i:s.u') === '00:00:00.000000' ? $date->format('Y-m-d')
            : throw new InvalidArgumentException('Tanggal kontrak tidak boleh membawa jam.');
    }
}
