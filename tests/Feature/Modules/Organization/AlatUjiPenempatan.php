<?php

namespace Tests\Feature\Modules\Organization;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;

/** Alat bantu bersama untuk tes penempatan. Tanggal contohnya tahun 2026. */
final class AlatUjiPenempatan
{
    /** Jabatan yang dipakai badan hukum itu. $urutan adalah tinggi golongannya, dan yang sama memakai golongan yang sama. */
    public static function jabatan(LegalEntity $badan, ?int $urutan = null, string $sejak = '2026-01-01'): Position
    {
        $golongan = ($urutan === null ? null : JobGrade::query()->firstWhere('rank', $urutan))
            ?? JobGrade::factory()->create($urutan === null ? [] : ['rank' => $urutan]);
        $jabatan = PositionGrade::factory()->for($golongan)->create(['effective_from' => $sejak])->position;
        LegalEntityPosition::factory()->for($badan)->for($jabatan)->create();

        return $jabatan;
    }

    /** @return array{legalEntity: LegalEntity, branch: Branch, department: mixed, position: Position} */
    public static function unit(?LegalEntity $badan = null, ?int $urutan = null): array
    {
        $badan ??= LegalEntity::factory()->create();

        return [
            'legalEntity' => $badan,
            'branch' => Branch::factory()->for($badan)->create(),
            'department' => LegalEntityDepartment::factory()->for($badan)->create()->department,
            'position' => self::jabatan($badan, $urutan),
        ];
    }
}
