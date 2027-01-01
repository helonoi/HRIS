<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\AccountStatus;
use App\Filament\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Actions\ChangeUserRoles;
use App\Modules\Core\Actions\SwitchAccount;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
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

    /** Dibaca sekali per permintaan, dan dikosongkan sesudah tombolnya dipakai. */
    private ?AccountStatus $accountStatus = null;

    public function mount(int|string $record): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount($record);

        /** @var User $actor */
        $actor = Auth::user();
        app(AccessLogger::class)->record($actor, AccessAction::View, $this->getRecord());
    }

    #[Unexposed]
    public function accountStatus(): AccountStatus
    {
        $user = $this->getRecord();

        return $this->accountStatus ??= AccountStatus::of([$user])[$user->id];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        // Dua tombol, bukan satu yang membalik status: bila orang lain sudah menutupnya, klik kedua tidak membukanya lagi.
        return [
            $this->switchAction('closeAccount', from: AccountStatus::Open)->label('Tutup akun')->icon(Heroicon::OutlinedLockClosed)->color('danger')
                ->modalDescription('Pemiliknya tidak bisa login lagi, dan sesinya yang masih terbuka langsung berhenti. Peran dan datanya tidak berubah.')
                ->successNotificationTitle('Akun ditutup'),
            $this->switchAction('openAccount', from: AccountStatus::Closed)->label('Buka akun')->icon(Heroicon::OutlinedLockOpen)->color('gray')
                ->modalDescription('Pemiliknya bisa login lagi dengan peran yang sama.')
                ->successNotificationTitle('Akun dibuka'),
        ];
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

    private function switchAction(string $name, AccountStatus $from): Action
    {
        return Action::make($name)
            ->authorize('switchAccount')
            ->visible(fn (): bool => $this->accountStatus() === $from)
            ->requiresConfirmation()
            ->modalHeading(fn (Action $action, User $record): string => "{$action->getLabel()} {$record->name}?")
            ->modalSubmitActionLabel(fn (Action $action): string => (string) $action->getLabel())
            ->action(function (Action $action, User $record) use ($from): void {
                app(SwitchAccount::class)->handle($record, open: $from === AccountStatus::Closed);
                $record->refresh();
                $this->accountStatus = null;
                $action->success();
            });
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
