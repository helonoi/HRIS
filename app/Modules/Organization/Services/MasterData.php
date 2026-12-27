<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;

/** Aturan bersama data induk: badan hukum, cabang, departemen, jabatan, dan golongan. Internal modul Organization. */
final class MasterData
{
    /**
     * Dipanggil di dalam transaksi yang menyimpan pilihannya. Kuncinya menahan penonaktifan dan penghapusan sampai
     * transaksi itu selesai, tetapi tidak menahan orang lain yang memilih data yang sama.
     *
     * @throws MasterDataRejected Datanya nonaktif atau sudah dihapus, menurut database dan bukan menurut model yang diterima.
     */
    public static function requireActive(LegalEntity|Branch|Department|Position|JobGrade $record): void
    {
        if ($record->newQuery()->whereKey($record->getKey())->sharedLock()->value('is_active') !== true) {
            throw new MasterDataRejected(self::label($record).' ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.');
        }
    }

    /**
     * Seluruh unit sebuah penempatan, dengan kunci dan aturan yang sama seperti requireActive(). Urutannya sama dengan
     * perintah lain, yaitu badan hukum lebih dulu dan penanda paling akhir, supaya tidak saling menunggu.
     *
     * @throws MasterDataRejected Salah satunya nonaktif, atau cabang, departemen, atau jabatannya tidak dipakai badan hukum itu.
     */
    public static function requireActiveUnit(LegalEntity $legalEntity, Branch $branch, Department $department, Position $position): void
    {
        self::requireActive($legalEntity);
        self::requireActive($branch);
        self::requireActive($department);
        self::requireActive($position);

        // Barisnya sudah dikunci di atas, jadi cabang ini tidak bisa dipindah sampai transaksinya selesai.
        if (Branch::query()->whereKey($branch->id)->where('legal_entity_id', $legalEntity->id)->doesntExist()) {
            throw new MasterDataRejected('Cabang ini milik badan hukum lain.');
        }

        $marks = [
            'Departemen' => LegalEntityDepartment::query()->where('department_id', $department->id),
            'Jabatan' => LegalEntityPosition::query()->where('position_id', $position->id),
        ];

        foreach ($marks as $label => $mark) {
            if ($mark->where('legal_entity_id', $legalEntity->id)->sharedLock()->value('is_active') !== true) {
                throw new MasterDataRejected("{$label} ini tidak dipakai di badan hukum itu, atau penandanya nonaktif.");
            }
        }
    }

    /** Sebutan jenis datanya di awal pesan penolakan. */
    public static function label(LegalEntity|Branch|Department|Position|JobGrade $record): string
    {
        return match ($record::class) {
            LegalEntity::class => 'Badan hukum',
            Branch::class => 'Cabang',
            Department::class => 'Departemen',
            Position::class => 'Jabatan',
            JobGrade::class => 'Golongan',
        };
    }
}
