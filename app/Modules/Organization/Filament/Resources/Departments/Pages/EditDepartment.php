<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Departments\Pages;

use App\Modules\Organization\Filament\Resources\Departments\DepartmentResource;
use App\Modules\Organization\Models\Department;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** @extends EditRecord<Department> */
final class EditDepartment extends EditRecord
{
    protected static string $resource = DepartmentResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array{name: string, legal_entity_ids: array<int>} Isi formulir saat dibuka. Isian yang tidak diganti memakai isi database, supaya perubahan orang lain tidak tertimpa. */
    #[Locked]
    public array $opened;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Department $department */
        $department = $this->getRecord();

        return $this->opened = ['name' => $department->name, 'legal_entity_ids' => $department->legalEntities->modelKeys()];
    }

    /**
     * @param  Department  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $name = $data['name'] === $this->opened['name'] ? $record->name : $data['name'];

        return DepartmentResource::save($name, $this->opened['legal_entity_ids'], $data['legal_entity_ids'], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
