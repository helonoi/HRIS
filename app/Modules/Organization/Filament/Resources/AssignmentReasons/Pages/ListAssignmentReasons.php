<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages;

use App\Modules\Organization\Filament\Resources\AssignmentReasons\AssignmentReasonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListAssignmentReasons extends ListRecords
{
    protected static string $resource = AssignmentReasonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
