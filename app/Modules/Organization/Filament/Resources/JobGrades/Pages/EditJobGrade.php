<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\JobGrades\Pages;

use App\Modules\Organization\Filament\Resources\JobGrades\JobGradeResource;
use App\Modules\Organization\Models\JobGrade;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

/** @extends EditRecord<JobGrade> */
final class EditJobGrade extends EditRecord
{
    private const array FIELDS = ['name', 'rank'];

    protected static string $resource = JobGradeResource::class;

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
     * @param  JobGrade  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $changed = array_diff_assoc($data, $this->opened);

        return JobGradeResource::save([...Arr::only($record->attributesToArray(), self::FIELDS), ...$changed], $record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
