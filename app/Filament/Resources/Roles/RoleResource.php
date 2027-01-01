<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles;

use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Models\Role;
use App\Modules\Core\Enums\SystemRole;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** Sengaja tanpa tombol hapus: menghapus peran mencabut akses pemiliknya tanpa catatan per orang. */
final class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static ?string $slug = 'peran';

    protected static ?string $modelLabel = 'peran';

    protected static ?string $pluralModelLabel = 'peran';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')
                ->label('Nama peran')
                ->required()
                ->trim()
                ->maxLength(255)
                ->unique()
                ->rule(fn (): Closure => self::checkName(...)),
            Section::make('Izin')
                // Yang hanya boleh menambah peran tetap bisa membuat peran kosong.
                ->visible(fn (): bool => Auth::user()?->can('Update:Role') ?? false)
                ->schema(PermissionFields::components(...)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['permissions', 'users']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama peran')->description(self::whyLocked(...)),
                TextColumn::make('permissions_count')->label('Jumlah izin'),
                TextColumn::make('users_count')->label('Jumlah pengguna'),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/tambah'),
            'edit' => EditRole::route('/{record}/ubah'),
        ];
    }

    private static function checkName(string $attribute, mixed $value, Closure $fail): void
    {
        $name = Str::lower(Str::squish((string) $value));

        if (str_contains($name, ',')) {
            // Riwayat peran pengguna di `audits` berupa teks yang dipisah koma.
            $fail('Nama peran tidak boleh memuat koma.');
        }

        // Peran bernama persis sama akan diberi izin system admin oleh core:beri-system-admin.
        if (in_array($name, array_map(fn (SystemRole $role): string => Str::lower($role->value), SystemRole::cases()), true)) {
            $fail('Nama ini dipakai peran bawaan aplikasi. Pilih nama lain.');
        }
    }

    private static function whyLocked(Role $record): ?string
    {
        return match (true) {
            SystemRole::tryFrom($record->name) !== null => 'Peran bawaan aplikasi, tidak bisa diubah.',
            Auth::user()?->roles->contains($record) => 'Peran Anda sendiri, hanya bisa diubah orang lain.',
            default => null,
        };
    }
}
