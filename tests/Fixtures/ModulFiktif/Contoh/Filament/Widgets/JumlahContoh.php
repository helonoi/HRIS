<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;
use Tests\Fixtures\ModulFiktif\Contoh\Models\Contoh;

final class JumlahContoh extends StatsOverviewWidget
{
    /** Langsung tampil di dasbor, supaya isinya terbaca di satu permintaan. */
    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Gate::allows('viewAny', Contoh::class);
    }

    protected function getStats(): array
    {
        return [Stat::make('Jumlah contoh fiktif', 7)];
    }
}
