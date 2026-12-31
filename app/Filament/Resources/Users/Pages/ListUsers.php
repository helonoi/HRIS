<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\AccountStatus;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\Auth;

final class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /**
     * Tanpa atribut Url milik induknya, supaya email yang dicari tidak masuk alamat halaman, riwayat browser, dan log
     * server web.
     *
     * @var ?string
     */
    public $tableSearch = '';

    public function mount(): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount();

        /** @var User $actor */
        $actor = Auth::user();
        app(AccessLogger::class)->record($actor, AccessAction::View, User::class);
    }

    /** Status semua baris dibaca sekali per permintaan. */
    #[Unexposed]
    public function accountStatus(User $user): AccountStatus
    {
        return once(fn (): array => AccountStatus::of($this->getTableRecords()))[$user->id];
    }
}
