<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\PermissionFields;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\Role;
use App\Modules\Core\Actions\ChangeRolePermissions;
use Filament\Resources\Pages\CreateRecord;

/** @extends CreateRecord<Role> */
final class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    protected static bool $canCreateAnother = false;

    /** Perannya ikut batal bila izinnya ditolak. */
    protected ?bool $hasDatabaseTransactions = true;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Role
    {
        $role = Role::query()->create(['name' => $data['name']]);
        $permissions = PermissionFields::selected($this->data['izin'] ?? []);

        // Action butuh izin Update:Role, sedangkan peran kosong cukup dengan Create:Role.
        return $permissions === [] ? $role : app(ChangeRolePermissions::class)->handle($role, grant: $permissions);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
