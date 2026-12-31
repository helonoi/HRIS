<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Role;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Hanya untuk mengubah peran, serta menutup dan membuka akun. Tanpa $recordTitleAttribute, supaya nama orang tidak
 * menjadi judul halaman dan tersimpan di riwayat browser.
 */
final class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'pengguna';

    protected static ?string $modelLabel = 'pengguna';

    protected static ?string $pluralModelLabel = 'pengguna';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label('Nama'),
            TextEntry::make('email')->label('Email'),
            TextEntry::make('status')->label('Status akun')->badge()
                ->state(fn (EditUser $livewire): AccountStatus => $livewire->accountStatus())
                ->helperText(fn (EditUser $livewire): ?string => $livewire->accountStatus() === AccountStatus::OwnerLeft
                    ? 'Pemilik akun ini tercatat sudah keluar atau batal bergabung, jadi akunnya tertutup sendiri dan tidak bisa dibuka dari sini. Akses kembali bila catatan itu dibatalkan, atau bila ia dicatat masuk lagi.'
                    : null),
            CheckboxList::make('peran')
                ->options(fn (): array => Role::query()->orderBy('name')->pluck('name', 'id')->all())
                ->columns(3)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->wrap()
                    ->description(fn (User $record): ?string => $record->is(Auth::user()) ? 'Akun Anda sendiri, perannya hanya bisa diubah orang lain.' : null),
                TextColumn::make('email')->label('Email')->searchable(),
                TextColumn::make('roles.name')->label('Peran')->placeholder('Belum ada peran'),
                TextColumn::make('status')->label('Status akun')->badge()
                    ->state(fn (User $record, ListUsers $livewire): AccountStatus => $livewire->accountStatus($record)),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'edit' => EditUser::route('/{record}/ubah'),
        ];
    }
}
