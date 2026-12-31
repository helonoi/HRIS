<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Roles\PermissionFields;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\Role;
use App\Modules\Core\Actions\ChangeRolePermissions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** @extends EditRecord<Role> */
final class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /**
     * Isi formulir saat dibuka. Yang disimpan hanya selisihnya, supaya perubahan orang lain sesudah itu tidak hilang.
     *
     * @var array{name: string, permissions: list<string>}
     */
    #[Locked]
    public array $opened;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->opened = ['name' => $data['name'], 'permissions' => $this->getRecord()->permissions()->pluck('name')->all()];

        return ['name' => $data['name'], 'izin' => PermissionFields::group($this->opened['permissions'])];
    }

    /**
     * @param  Role  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $permissions = PermissionFields::selected($this->data['izin'] ?? []);

        // Dipanggil juga bila izinnya tidak berubah: di sini peran dikunci dan policy diperiksa ulang.
        $role = app(ChangeRolePermissions::class)->handle(
            $record,
            grant: array_values(array_diff($permissions, $this->opened['permissions'])),
            revoke: array_values(array_diff($this->opened['permissions'], $permissions)),
        );

        if ($data['name'] !== $this->opened['name']) {
            $role->update(['name' => $data['name']]);
        }

        $this->opened = ['name' => $data['name'], 'permissions' => $permissions];

        return $role;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }
}
