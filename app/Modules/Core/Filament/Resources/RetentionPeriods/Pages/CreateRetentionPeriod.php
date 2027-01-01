<?php

declare(strict_types=1);

namespace App\Modules\Core\Filament\Resources\RetentionPeriods\Pages;

use App\Models\User;
use App\Modules\Core\Actions\SaveRetentionPeriod;
use App\Modules\Core\Exceptions\RetentionPeriodRejected;
use App\Modules\Core\Filament\Resources\RetentionPeriods\RetentionPeriodResource;
use App\Modules\Core\Models\RetentionPeriod;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** @extends CreateRecord<RetentionPeriod> */
final class CreateRetentionPeriod extends CreateRecord
{
    protected static string $resource = RetentionPeriodResource::class;

    protected static bool $canCreateAnother = false;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): RetentionPeriod
    {
        /** @var User $recorder */
        $recorder = Auth::user();

        try {
            return app(SaveRetentionPeriod::class)->handle(
                $data['data_type'], (int) $data['months'], new CarbonImmutable($data['effective_from']), $data['policy_reference'], $recorder,
            );
        } catch (RetentionPeriodRejected $exception) {
            // Isian lainnya sudah diperiksa formulirnya, jadi yang masih bisa ditolak hanya tanggalnya.
            throw ValidationException::withMessages(['data.effective_from' => $exception->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
