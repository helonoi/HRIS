<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Actions;

use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Contracts\Services\ContractChange;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Mengakhiri kontrak lebih awal, misalnya karena karyawannya keluar atau pindah badan hukum. Hanya bisa satu kali. Siapa
 * yang mengakhiri tercatat di riwayat perubahan. Hak aksesnya diperiksa pemanggil. Internal modul Contracts.
 */
final readonly class EndEmploymentContract
{
    /**
     * @param  DateTimeInterface  $endedOn  Hari terakhir kontraknya berlaku. Kontrak berikutnya bisa mulai sehari sesudahnya.
     *
     * @throws ContractRejected Kontraknya sudah diakhiri atau dibatalkan, atau tanggalnya di luar masa kontrak.
     * @throws InvalidArgumentException Tanggalnya membawa jam selain 00:00:00.
     */
    public function handle(EmploymentContract $contract, DateTimeInterface $endedOn): void
    {
        $day = ContractChange::day($endedOn);

        DB::transaction(function () use ($contract, $day): void {
            $current = ContractChange::reread($contract);

            $problem = match (true) {
                $current->ended_on !== null => 'Kontrak ini sudah diakhiri. Bila tanggalnya salah, batalkan kontraknya, lalu catat ulang.',
                $day < $current->starts_on->format('Y-m-d') => 'Tanggal diakhiri tidak boleh sebelum tanggal mulai.',
                $current->ends_on !== null && $day >= $current->ends_on->format('Y-m-d') => 'Tanggal diakhiri harus sebelum tanggal berakhir di kontraknya. Kontrak yang berjalan sampai akhir tidak perlu diakhiri.',
                default => null,
            };

            if ($problem !== null) {
                throw new ContractRejected($problem);
            }

            $current->forceFill(['ended_on' => $day])->save();
        });
    }
}
