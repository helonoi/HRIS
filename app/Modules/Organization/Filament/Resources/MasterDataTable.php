<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources;

use App\Modules\Organization\Actions\DeleteAssignmentReason;
use App\Modules\Organization\Actions\DeleteMasterData;
use App\Modules\Organization\Actions\SwitchAssignmentReason;
use App\Modules\Organization\Actions\SwitchMasterData;
use App\Modules\Organization\Exceptions\AssignmentReasonRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

/** Kolom status dan tombol baris yang sama di semua daftar data induk. */
final class MasterDataTable
{
    public static function status(): TextColumn
    {
        return TextColumn::make('is_active')->label('Status')->badge()
            ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Nonaktif')
            ->color(fn (bool $state): string => $state ? 'success' : 'gray');
    }

    /** @return list<Action> */
    public static function actions(): array
    {
        return [
            EditAction::make(),
            // Dua tombol, bukan satu yang membalik status: bila orang lain sudah menonaktifkannya, klik kedua tidak mengaktifkannya lagi.
            self::switchAction('deactivate', false)->label('Nonaktifkan')->icon(Heroicon::OutlinedNoSymbol)->color('gray')
                ->modalDescription('Data yang sudah memakainya tidak berubah, tetapi tidak bisa dipilih lagi untuk data baru.')
                ->successNotificationTitle('Dinonaktifkan'),
            self::switchAction('activate', true)->label('Aktifkan')->icon(Heroicon::OutlinedCheckCircle)->color('gray')
                ->modalDescription('Bisa dipilih lagi untuk data baru.')
                ->successNotificationTitle('Diaktifkan'),
            DeleteAction::make()->action(fn (DeleteAction $action, LegalEntity|Branch|Department|Position|JobGrade|AssignmentReason $record) => self::attempt(
                $action, fn () => $record instanceof AssignmentReason ? app(DeleteAssignmentReason::class)->handle($record) : app(DeleteMasterData::class)->handle($record),
            )),
        ];
    }

    private static function switchAction(string $name, bool $active): Action
    {
        return Action::make($name)
            ->authorize('update')
            ->visible(fn (LegalEntity|Branch|Department|Position|JobGrade|AssignmentReason $record): bool => $record->is_active !== $active)
            ->requiresConfirmation()
            ->modalHeading(fn (Action $action): string => "{$action->getLabel()} {$action->getRecordTitle()}")
            ->action(fn (Action $action, LegalEntity|Branch|Department|Position|JobGrade|AssignmentReason $record) => self::attempt(
                $action, fn () => $record instanceof AssignmentReason ? app(SwitchAssignmentReason::class)->handle($record, $active) : app(SwitchMasterData::class)->handle($record, $active),
            ));
    }

    /** Penolakan tampil sebagai pesan, bukan galat. */
    private static function attempt(Action $action, Closure $do): void
    {
        try {
            $do();
            $action->success();
        } catch (MasterDataRejected|AssignmentReasonRejected $exception) {
            $action->failureNotificationTitle('Tidak ada yang berubah')->failureNotificationBody($exception->getMessage())->failure();
        }
    }
}
