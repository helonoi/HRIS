<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Services\MasterData;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Menambah cabang, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveBranch
{
    /**
     * @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai di badan hukum yang sama.
     * @throws MasterDataRejected Cabang baru atau cabang pindahan memilih badan hukum nonaktif, atau cabang pindahannya sudah dipakai penempatan.
     */
    public function handle(LegalEntity $legalEntity, string $name, BranchTimeZone $timeZone, Branch $branch = new Branch): Branch
    {
        $branch->name = NameCleaner::clean($name);
        $branch->time_zone = $timeZone;
        $branch->legalEntity()->associate($legalEntity);

        try {
            DB::transaction(function () use ($legalEntity, $branch): void {
                // Hanya bila badan hukumnya berubah, supaya data cabang di badan hukum nonaktif tetap bisa diperbaiki.
                if ($branch->isDirty('legal_entity_id')) {
                    MasterData::requireActive($legalEntity);
                }

                $branch->save();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'branches_legal_entity_id_name_unique'
                ? new NameRejected('Nama cabang ini sudah dipakai di badan hukum yang sama.')
                : $exception;
        } catch (QueryException $exception) {
            // Penempatan merujuk cabang bersama badan hukumnya. Baris yang sudah dibatalkan pun tetap merujuknya.
            throw $exception->getCode() === '23503' && str_contains($exception->getMessage(), 'constraint "employee_assignments_branch_id_foreign"')
                ? new MasterDataRejected('Cabang ini sudah dipakai di penempatan karyawan, jadi tidak bisa dipindah ke badan hukum lain. Buat cabang baru di sana.')
                : $exception;
        }

        return $branch;
    }
}
