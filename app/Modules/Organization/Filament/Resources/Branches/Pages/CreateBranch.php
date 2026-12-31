<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Branches\Pages;

use App\Modules\Organization\Filament\Resources\Branches\BranchResource;
use App\Modules\Organization\Models\Branch;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Branch> */
final class CreateBranch extends CreateRecord
{
    protected static string $resource = BranchResource::class;

    protected static bool $canCreateAnother = false;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Branch
    {
        return BranchResource::save($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
