<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Departments\Pages;

use App\Modules\Organization\Filament\Resources\Departments\DepartmentResource;
use App\Modules\Organization\Models\Department;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Department> */
final class CreateDepartment extends CreateRecord
{
    protected static string $resource = DepartmentResource::class;

    protected static bool $canCreateAnother = false;

    protected ?bool $hasDatabaseTransactions = true;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Department
    {
        return DepartmentResource::save($data['name'], [], $data['legal_entity_ids']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
