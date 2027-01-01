<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\User;
use App\Modules\Core\Exceptions\RetentionPeriodRejected;
use App\Modules\Core\Models\RetentionPeriod;
use App\Modules\Core\Services\RetainedDataTypes;
use App\Modules\Core\Services\RetentionDates;
use App\Modules\Core\Services\RetentionPeriods;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Mencatat masa simpan satu jenis data mulai tanggal tertentu. Salah ketik diperbaiki dengan mencatat lagi pada tanggal
 * berlaku yang sama, atau hari ini bila tanggal itu sudah lewat. Yang memendekkan baru berlaku setelah jeda, supaya salah
 * ketik tidak langsung menghapus data. Hak aksesnya diperiksa pemanggil. Internal modul Core.
 */
final readonly class SaveRetentionPeriod
{
    private const int DELAY_DAYS = 7;

    public function __construct(private RetainedDataTypes $types, private RetentionPeriods $periods) {}

    /** Tanggal berlaku paling cepat untuk masa simpan yang baru diisi atau dipendekkan. */
    public static function earliestReduction(): CarbonImmutable
    {
        return RetentionDates::today()->addDays(self::DELAY_DAYS);
    }

    /**
     * @param  DateTimeInterface  $effectiveFrom  Paling cepat hari ini di WIB.
     * @param  string  $policyReference  Judul atau nomor dokumen, tanpa nama orang, karena barisnya tidak bisa dihapus.
     *
     * @throws RetentionPeriodRejected Salah satu isiannya ditolak.
     * @throws InvalidArgumentException Tanggal berlaku membawa jam selain 00:00:00.
     */
    public function handle(string $dataType, int $months, DateTimeInterface $effectiveFrom, string $policyReference, User $recorder): RetentionPeriod
    {
        $from = RetentionDates::day($effectiveFrom, 'Tanggal berlaku');
        $reference = Str::trim($policyReference);
        $earliest = self::earliestReduction();

        return match (true) {
            $months < 1 => throw new RetentionPeriodRejected('Masa simpan harus lebih dari nol bulan.'),
            $from->lessThan(RetentionDates::today()) => throw new RetentionPeriodRejected('Tanggal berlaku tidak boleh sebelum hari ini.'),
            $reference === '' => throw new RetentionPeriodRejected('Rujukan dokumen kebijakan tidak boleh kosong.'),
            ! isset($this->types->all()[$dataType]) => throw new RetentionPeriodRejected("Jenis data {$dataType} tidak terdaftar."),
            $from->lessThan($earliest) && $this->shortens($dataType, $months, $from) => throw new RetentionPeriodRejected(
                "Masa simpan yang baru diisi atau dipendekkan paling cepat berlaku {$earliest->translatedFormat('j F Y')}.",
            ),
            default => RetentionPeriod::query()->forceCreate([
                'data_type' => $dataType,
                'months' => $months,
                'effective_from' => $from->format('Y-m-d'),
                'policy_reference' => $reference,
                'recorder_id' => $recorder->id,
            ]),
        };
    }

    /**
     * Lebih pendek daripada yang berlaku hari ini dan yang sudah tercatat untuk tanggal itu. Yang kedua ikut dibandingkan,
     * supaya salah ketik yang belum berlaku bisa diganti dengan yang lebih panjang tanpa menunggu jeda lagi.
     */
    private function shortens(string $dataType, int $months, DateTimeInterface $from): bool
    {
        $recorded = $this->periods->monthsOn($dataType, $from);

        // Tanpa pengaturan tidak ada yang dihapus, jadi pengisian pertama selalu memendekkan.
        return $recorded === null || $months < min($recorded, $this->periods->monthsOn($dataType, RetentionDates::today()) ?? $recorded);
    }
}
