<?php

declare(strict_types=1);

namespace App\Modules\Core\Filament\Resources\RetentionPeriods\Pages;

use App\Modules\Core\Contracts\RetentionType;
use App\Modules\Core\Filament\Resources\RetentionPeriods\RetentionPeriodResource;
use App\Modules\Core\Models\RetentionPeriod;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListRetentionPeriods extends ListRecords
{
    protected static string $resource = RetentionPeriodResource::class;

    public function getSubheading(): ?string
    {
        $recorded = RetentionPeriod::query()->distinct()->pluck('data_type')->flip()->all();
        $missing = array_map(fn (RetentionType $type): string => $type->label(), array_diff_key(RetentionPeriodResource::types(), $recorded));

        return $missing === [] ? null : 'Belum diatur: '.implode(', ', $missing).'. Datanya tidak dihapus sampai masa simpannya diisi.';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->visible(fn (): bool => RetentionPeriodResource::types() !== [])];
    }
}
