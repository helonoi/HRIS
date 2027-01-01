<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Employees\Pages;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Organization\Filament\Resources\Employees\EmployeeResource;
use App\Modules\Organization\Models\Employee;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

final class ListEmployees extends ListRecords
{
    protected static string $resource = EmployeeResource::class;

    /**
     * Tanpa atribut Url milik induknya, supaya nama yang dicari tidak masuk alamat halaman, riwayat browser, dan log
     * server web.
     *
     * @var ?string
     */
    public $tableSearch = '';

    /** Hanya berjalan saat halaman dibuka. Mencari, menyaring, dan pindah halaman tidak tercatat lagi. */
    public function mount(): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount();

        /** @var User $actor */
        $actor = Auth::user();
        app(AccessLogger::class)->record($actor, AccessAction::View, Employee::class);
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Tambah karyawan')];
    }

    public function getSubheading(): ?string
    {
        return EmployeeResource::seesEveryone() ? null : 'Karyawan di semua jenjang di bawah Anda.';
    }
}
