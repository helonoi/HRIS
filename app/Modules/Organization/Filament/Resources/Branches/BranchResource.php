<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Branches;

use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\Branches\Pages\CreateBranch;
use App\Modules\Organization\Filament\Resources\Branches\Pages\EditBranch;
use App\Modules\Organization\Filament\Resources\Branches\Pages\ListBranches;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class BranchResource extends Resource
{
    protected static ?string $model = Branch::class;

    protected static ?string $slug = 'cabang';

    protected static ?string $modelLabel = 'cabang';

    protected static ?string $pluralModelLabel = 'cabang';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('legal_entity_id')->label('Badan hukum')->required()
                // Yang nonaktif hanya ditawarkan bila cabang ini memang miliknya.
                ->options(fn (?Branch $record): array => LegalEntity::query()->where('is_active', true)
                    ->orWhere('id', $record?->legal_entity_id)->orderBy('name')->pluck('name', 'id')->all()),
            TextInput::make('name')->label('Nama')->required(),
            Select::make('time_zone')->label('Zona waktu')->required()
                ->options(array_combine(
                    array_column(BranchTimeZone::cases(), 'value'),
                    array_map(fn (BranchTimeZone $zone): string => $zone->label(), BranchTimeZone::cases()),
                )),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('legalEntity.name')->label('Badan hukum')->searchable()->sortable(),
                TextColumn::make('time_zone')->label('Zona waktu')->formatStateUsing(fn (BranchTimeZone $state): string => $state->label()),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBranches::route('/'),
            'create' => CreateBranch::route('/tambah'),
            'edit' => EditBranch::route('/{record}/ubah'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException Penolakan dari Action, ditampilkan di isiannya.
     */
    public static function save(array $data, Branch $branch = new Branch): Branch
    {
        try {
            return app(SaveBranch::class)->handle(
                LegalEntity::query()->findOrFail($data['legal_entity_id']), $data['name'], BranchTimeZone::from($data['time_zone']), $branch,
            );
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        } catch (MasterDataRejected $exception) {
            throw ValidationException::withMessages(['data.legal_entity_id' => $exception->getMessage()]);
        }
    }
}
