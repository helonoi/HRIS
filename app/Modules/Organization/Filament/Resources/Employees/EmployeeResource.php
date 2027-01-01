<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Employees;

use App\Models\User;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Modules\Organization\Filament\Resources\Employees\Pages\ListEmployees;
use App\Modules\Organization\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Services\EmployeeDirectory;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Tanpa $recordTitleAttribute, supaya nama orang tidak menjadi judul halaman dan tersimpan di riwayat browser. */
final class EmployeeResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $slug = 'karyawan';

    protected static ?string $modelLabel = 'karyawan';

    protected static ?string $pluralModelLabel = 'karyawan';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (): Builder {
                /** @var User $user */
                $user = Auth::user();

                return app(EmployeeDirectory::class)->listFor($user);
            })
            ->defaultSort('name')
            ->searchPlaceholder('Cari nama atau nomor induk')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable()->wrap(),
                TextColumn::make('employee_number')->label('Nomor induk')->searchable()->sortable(),
                TextColumn::make('position_name')->label('Jabatan')->sortable()->placeholder('-'),
                TextColumn::make('department_name')->label('Departemen')->sortable()->placeholder('-'),
                TextColumn::make('branch_name')->label('Cabang')->sortable()->placeholder('-'),
                TextColumn::make('legal_entity_name')->label('Badan hukum')->sortable()->placeholder('-'),
                TextColumn::make('status')->label('Status')->badge()->placeholder('Belum berlaku')
                    ->formatStateUsing(fn (string $state): string => AssignmentStatus::from($state)->label())
                    ->color(fn (string $state): string => self::statusColor(AssignmentStatus::from($state))),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->multiple()->options(array_combine(
                    array_column(AssignmentStatus::cases(), 'value'),
                    array_map(fn (AssignmentStatus $status): string => $status->label(), AssignmentStatus::cases()),
                )),
                // Yang nonaktif ikut ditawarkan, karena masih bisa dipakai di penempatan lama.
                SelectFilter::make('legal_entity_id')->label('Badan hukum')
                    ->options(fn (): array => LegalEntity::query()->orderBy('name')->pluck('name', 'id')->all()),
                // Dikelompokkan, karena dua badan hukum boleh punya cabang bernama sama.
                SelectFilter::make('branch_id')->label('Cabang')
                    ->options(fn (): array => Branch::query()->with('legalEntity')->orderBy('name')->get()
                        ->groupBy('legalEntity.name')->sortKeys()->map->pluck('name', 'id')->toArray()),
                SelectFilter::make('department_id')->label('Departemen')
                    ->options(fn (): array => Department::query()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            // Tanpa karyawannya, karena setiap baris di sini pasti terlihat dan jenjangnya tidak perlu ditelusuri lagi per baris.
            ->recordActions([ViewAction::make()->authorize('view', Employee::class)])
            ->emptyStateHeading('Tidak ada karyawan yang bisa ditampilkan')
            ->emptyStateDescription(fn (): ?string => self::seesEveryone() ? null
                : 'Yang tampil hanya karyawan di bawah Anda. Bila seharusnya ada, minta HR memeriksa atasan mereka dan hubungan akun Anda ke data karyawan.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmployees::route('/'),
            // Sebelum 'view', supaya `tambah` tidak dibaca sebagai id karyawan.
            'create' => CreateEmployee::route('/tambah'),
            'view' => ViewEmployee::route('/{record}'),
        ];
    }

    public static function seesEveryone(): bool
    {
        return Auth::user()?->can('viewAll', Employee::class) ?? false;
    }

    public static function statusColor(?AssignmentStatus $status): string
    {
        return match ($status) {
            AssignmentStatus::Active => 'success',
            AssignmentStatus::Onboarding => 'info',
            AssignmentStatus::Exited, AssignmentStatus::DidNotJoin, null => 'gray',
        };
    }
}
