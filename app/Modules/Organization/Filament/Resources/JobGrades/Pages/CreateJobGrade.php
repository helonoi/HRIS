<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\JobGrades\Pages;

use App\Modules\Organization\Filament\Resources\JobGrades\JobGradeResource;
use App\Modules\Organization\Models\JobGrade;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<JobGrade> */
final class CreateJobGrade extends CreateRecord
{
    protected static string $resource = JobGradeResource::class;

    protected static bool $canCreateAnother = false;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): JobGrade
    {
        return JobGradeResource::save($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
