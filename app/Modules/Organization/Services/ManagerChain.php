<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Exceptions\AssignmentRejected;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Menjaga supaya rantai atasan tidak pernah melingkar, pada tanggal mana pun. Internal modul Organization. */
final class ManagerChain
{
    /**
     * Dipanggil sesudah penempatan karyawan ini ditulis atau dibatalkan, di dalam transaksi yang sudah mengunci
     * `employee_assignments`. Yang diperiksa semua penempatannya yang berlaku, karena pembatalan memperpanjang baris
     * sebelumnya. Lingkaran yang tidak melewati karyawan ini tidak dilaporkan.
     *
     * @throws AssignmentRejected Pesannya menyebut hari pertama lingkaran yang paling awal.
     */
    public static function requireNoLoop(int $employeeId): void
    {
        // Setiap penempatan berlaku sampai penempatan berikutnya, apa pun statusnya. Yang tidak bekerja tidak punya
        // atasan, tetapi barisnya baru disaring sesudah masa berlakunya dihitung.
        $links = 'select manager_id, daterange(effective_from, lead(effective_from) over (order by effective_from)) as valid
            from employee_assignments where voided_at is null and employee_id =';

        // Masa berlaku rantai adalah irisan masa berlaku semua mata rantainya. UNION, bukan UNION ALL: rantai yang sama
        // tidak ditelusuri dua kali, jadi lingkaran orang lain pun berhenti.
        $start = DB::scalar("with recursive chain (manager_id, valid) as (
                select manager_id, valid from ({$links} ?) as own where manager_id is not null
                union
                select link.manager_id, chain.valid * link.valid
                from chain cross join lateral ({$links} chain.manager_id) as link
                where link.manager_id is not null and chain.valid && link.valid
            ) select min(lower(valid)) from chain where manager_id = ?", [$employeeId, $employeeId]);

        if ($start !== null) {
            throw new AssignmentRejected('Rantai atasan karyawan ini melingkar mulai '.CarbonImmutable::parse($start)->translatedFormat('j F Y')
                .', karena salah satu atasan di atasnya juga menjadi bawahannya. Pilih atasan lain, atau ubah dulu atasan orang di atasnya.');
        }
    }
}
