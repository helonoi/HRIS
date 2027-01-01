<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Carbon\CarbonImmutable;

/** Rentang berlakunya perubahan golongan jabatan yang belum disimpan. Internal modul Organization. */
final class PositionGradeRange
{
    /**
     * Hari terakhir berlakunya, yaitu sehari sebelum perubahan berikutnya. Null bila tanpa batas akhir.
     *
     * @param  CarbonImmutable  $effectiveFrom  Berjam 00:00:00.
     */
    public static function through(Position $position, CarbonImmutable $effectiveFrom): ?CarbonImmutable
    {
        $next = PositionGrade::query()->where('position_id', $position->id)->whereNull('voided_at')
            ->where('effective_from', '>', EffectiveDate::day($effectiveFrom))->min('effective_from');

        return $next === null ? null : new CarbonImmutable($next)->subDay();
    }
}
