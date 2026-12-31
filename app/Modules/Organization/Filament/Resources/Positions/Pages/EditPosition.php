<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Positions\Pages;

use App\Modules\Organization\Filament\Resources\Positions\PositionResource;
use App\Modules\Organization\Models\Position;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** @extends EditRecord<Position> */
final class EditPosition extends EditRecord
{
    protected static string $resource = PositionResource::class;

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
        /** @var Position $position */
        $position = $this->getRecord();

        return $this->opened = ['name' => $position->name, 'legal_entity_ids' => $position->legalEntities->modelKeys()];
    }

    /**
     * @param  Position  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $name = $data['name'] === $this->opened['name'] ? $record->name : $data['name'];

        return PositionResource::save($name, $this->opened['legal_entity_ids'], $data['legal_entity_ids'], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
