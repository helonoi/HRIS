<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Services;

use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Organization\Models\Employee;
use DateTimeInterface;
use InvalidArgumentException;

/** Yang dipakai bersama saat kontrak dicatat, diakhiri, dan dibatalkan. Internal modul Contracts. */
final class ContractChange
{
    /**
     * Dipanggil sebagai perintah pertama di dalam transaksi. Dua perubahan bersamaan bisa saling menunggu di constraint
     * tumpang tindih, jadi antre di karyawannya dulu. Yang dibaca sesudahnya sudah memuat perubahan orang sebelumnya.
     */
    public static function queue(int $employeeId): void
    {
        Employee::query()->whereKey($employeeId)->lock('for no key update')->value('id');
    }

    /**
     * Antre, lalu membaca ulang kontraknya. $stale bisa sudah basi, jadi tidak ikut diubah.
     *
     * @throws ContractRejected Kontraknya sudah dibatalkan.
     */
    public static function reread(EmploymentContract $stale): EmploymentContract
    {
        self::queue($stale->employee_id);
        $current = EmploymentContract::query()->findOrFail($stale->id);

        return $current->voided_at === null ? $current
            : throw new ContractRejected('Kontrak ini sudah dibatalkan. Muat ulang halaman, lalu periksa lagi.');
    }

    /**
     * Tanggal yang tertulis di objek, tanpa konversi zona waktu, berbentuk YYYY-MM-DD.
     *
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00, jadi mungkin sudah bergeser hari karena zona waktu.
     */
    public static function day(DateTimeInterface $date): string
    {
        return $date->format('H:i:s.u') === '00:00:00.000000' ? $date->format('Y-m-d')
            : throw new InvalidArgumentException('Tanggal kontrak tidak boleh membawa jam.');
    }
}
