<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Positions\Pages;

use App\Modules\Organization\Actions\CreatePosition as CreatePositionAction;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\Positions\PositionResource;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/** @extends CreateRecord<Position> */
final class CreatePosition extends CreateRecord
{
    protected static string $resource = PositionResource::class;

    protected static bool $canCreateAnother = false;

    protected ?bool $hasDatabaseTransactions = true;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Position
    {
        try {
            $position = app(CreatePositionAction::class)->handle(
                $data['name'], JobGrade::query()->findOrFail($data['job_grade_id']), new CarbonImmutable($data['effective_from']),
            );
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        } catch (MasterDataRejected $exception) {
            throw ValidationException::withMessages(['data.job_grade_id' => $exception->getMessage()]);
        }

        return PositionResource::save($position->name, [], $data['legal_entity_ids'], $position);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
