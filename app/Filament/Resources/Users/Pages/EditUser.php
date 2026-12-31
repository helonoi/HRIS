<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Actions\ChangeUserRoles;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/** @extends EditRecord<User> */
final class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Id peran saat halaman dibuka. Yang disimpan hanya selisihnya, supaya perubahan orang lain sesudah itu tidak hilang.
     *
     * @var list<int>
     */
    #[Locked]
    public array $opened;

    public function mount(int|string $record): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount($record);

        /** @var User $actor */
        $actor = Auth::user();
        app(AccessLogger::class)->record($actor, AccessAction::View, $this->getRecord());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->opened = array_values($this->getRecord()->roles()->pluck('id')->all());

        return ['peran' => $this->opened];
    }

    /**
     * Tidak menulis ke $record: isian selain peran, misalnya `data.email`, diabaikan.
     *
     * @param  User  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $user = app(ChangeUserRoles::class)->handle(
            $record,
            grant: $this->roles(array_diff($data['peran'], $this->opened)),
            revoke: $this->roles(array_diff($this->opened, $data['peran'])),
        );
        $this->opened = $data['peran'];

        return $user;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResourceUrl();
    }

    /**
     * @param  array<int, int>  $ids
     * @return list<Role>
     */
    private function roles(array $ids): array
    {
        return array_values(Role::query()->findMany($ids)->all());
    }
}
