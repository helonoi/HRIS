<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\EmployeeIdentities;
use App\Modules\Organization\Contracts\IdentityPresence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Internal modul Organization; pemanggil memakai EmployeeIdentities. */
final readonly class DatabaseEmployeeIdentities implements EmployeeIdentities
{
    public function presenceOf(array $employeeIds): array
    {
        // Diperiksa di database, supaya nomornya tidak pernah keluar dari sana, juga yang masih terenkripsi.
        $rows = DB::table('employees')
            // Tanpa parameter per id, yang jumlahnya dibatasi PostgreSQL.
            ->whereIntegerInRaw('id', $employeeIds)
            ->selectRaw('id, nik is not null as has_nik, npwp_number is not null as has_npwp')
            ->get();

        $presence = [];

        foreach ($rows as $row) {
            $presence[$row->id] = new IdentityPresence(hasNik: $row->has_nik, hasNpwp: $row->has_npwp);
        }

        $missing = array_diff($employeeIds, array_keys($presence));

        return $missing === [] ? $presence : throw new InvalidArgumentException('Karyawan tidak ada: '.implode(', ', $missing));
    }
}
