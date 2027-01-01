<?php

declare(strict_types=1);

namespace App\Modules\Core\Filament\Resources\Audits\Pages;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Filament\Resources\Audits\AuditResource;
use App\Modules\Core\Models\Audit;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

final class ListAudits extends ListRecords
{
    protected static string $resource = AuditResource::class;

    /** Hanya berjalan saat halaman dibuka. Menyaring dan pindah halaman adalah pembaruan Livewire, jadi tidak tercatat lagi. */
    public function mount(): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount();

        /** @var User $actor */
        $actor = Auth::user();
        app(AccessLogger::class)->record($actor, AccessAction::View, Audit::class);
    }
}
