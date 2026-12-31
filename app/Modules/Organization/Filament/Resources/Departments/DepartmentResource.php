<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Departments;

use App\Modules\Organization\Actions\ChangeLegalEntityMarks;
use App\Modules\Organization\Actions\SaveDepartment;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\Departments\Pages\CreateDepartment;
use App\Modules\Organization\Filament\Resources\Departments\Pages\EditDepartment;
use App\Modules\Organization\Filament\Resources\Departments\Pages\ListDepartments;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    protected static ?string $slug = 'departemen';

    protected static ?string $modelLabel = 'departemen';

    protected static ?string $pluralModelLabel = 'departemen';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama')->required(),
            CheckboxList::make('legal_entity_ids')->label('Dipakai di badan hukum')
                ->helperText('Hanya bisa dipilih untuk karyawan di badan hukum yang dicentang. Karyawan yang sudah memakainya tidak berubah.')
                // Yang nonaktif hanya ditawarkan bila memang sudah tercentang, supaya bisa dilepas.
                ->options(fn (?Department $record): array => LegalEntity::query()->where('is_active', true)
                    ->orWhereIn('id', $record?->legalEntities->modelKeys() ?? [])->orderBy('name')->pluck('name', 'id')->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('legalEntities.name')->label('Dipakai di')->badge()->color('gray')->placeholder('Belum dipakai'),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDepartments::route('/'),
            'create' => CreateDepartment::route('/tambah'),
            'edit' => EditDepartment::route('/{record}/ubah'),
        ];
    }

    /**
     * Dipanggil di dalam transaksi halamannya, supaya nama dan badan hukumnya tersimpan bersama atau tidak sama sekali.
     *
     * @param  array<int>  $before  Id badan hukum yang tercentang saat halaman dibuka.
     * @param  array<int>  $after
     *
     * @throws ValidationException Penolakan dari Action, ditampilkan di isiannya.
     */
    public static function save(string $name, array $before, array $after, Department $department = new Department): Department
    {
        try {
            $saved = app(SaveDepartment::class)->handle($name, $department);
            app(ChangeLegalEntityMarks::class)->handle($saved, $before, $after);

            return $saved;
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        } catch (MasterDataRejected $exception) {
            throw ValidationException::withMessages(['data.legal_entity_ids' => $exception->getMessage()]);
        }
    }
}
