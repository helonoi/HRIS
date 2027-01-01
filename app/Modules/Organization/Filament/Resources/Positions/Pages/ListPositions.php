<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Positions\Pages;

use App\Modules\Organization\Contracts\PositionGradeEntry;
use App\Modules\Organization\Contracts\PositionGrades;
use App\Modules\Organization\Filament\Resources\Positions\PositionResource;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\EffectiveDate;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListPositions extends ListRecords
{
    protected static string $resource = PositionResource::class;

    /** @var array<int, ?PositionGradeEntry>|null */
    private ?array $currentGrades = null;

    /** Dibaca sekali untuk semua baris di halaman ini, bukan satu query per baris. */
    public function currentGradeName(Position $position): ?string
    {
        $this->currentGrades ??= app(PositionGrades::class)->gradesFor(collect($this->getTableRecords()->items())->pluck('id')->all(), EffectiveDate::today());

        return $this->currentGrades[$position->id]?->name;
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
