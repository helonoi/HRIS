<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\JobGrades\Pages;

use App\Modules\Organization\Filament\Resources\JobGrades\JobGradeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListJobGrades extends ListRecords
{
    protected static string $resource = JobGradeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
