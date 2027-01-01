<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages;

use App\Modules\Organization\Filament\Resources\AssignmentReasons\AssignmentReasonResource;
use App\Modules\Organization\Models\AssignmentReason;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<AssignmentReason> */
final class CreateAssignmentReason extends CreateRecord
{
    protected static string $resource = AssignmentReasonResource::class;

    protected static bool $canCreateAnother = false;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): AssignmentReason
    {
        return AssignmentReasonResource::save($data['name']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
