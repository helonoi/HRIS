<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages;

use App\Modules\Organization\Filament\Resources\AssignmentReasons\AssignmentReasonResource;
use App\Modules\Organization\Models\AssignmentReason;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** @extends EditRecord<AssignmentReason> */
final class EditAssignmentReason extends EditRecord
{
    protected static string $resource = AssignmentReasonResource::class;

    /**
     * @param  AssignmentReason  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return AssignmentReasonResource::save($data['name'], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
