<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Branches\Pages;

use App\Modules\Organization\Filament\Resources\Branches\BranchResource;
use App\Modules\Organization\Models\Branch;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

/** @extends EditRecord<Branch> */
final class EditBranch extends EditRecord
{
    private const array FIELDS = ['legal_entity_id', 'name', 'time_zone'];

    protected static string $resource = BranchResource::class;

    /** @var array<string, mixed> Isi formulir saat dibuka. Isian yang tidak diganti memakai isi database, supaya perubahan orang lain tidak tertimpa. */
    #[Locked]
    public array $opened;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $this->opened = Arr::only($data, self::FIELDS);
    }

    /**
     * @param  Branch  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $changed = array_diff_assoc($data, $this->opened);

        return BranchResource::save([...Arr::only($record->attributesToArray(), self::FIELDS), ...$changed], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
