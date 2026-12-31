<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\LegalEntities;

use App\Modules\Organization\Actions\SaveLegalEntity;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\CreateLegalEntity;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\EditLegalEntity;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\ListLegalEntities;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Models\LegalEntity;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class LegalEntityResource extends Resource
{
    protected static ?string $model = LegalEntity::class;

    protected static ?string $slug = 'badan-hukum';

    protected static ?string $modelLabel = 'badan hukum';

    protected static ?string $pluralModelLabel = 'badan hukum';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLegalEntities::route('/'),
            'create' => CreateLegalEntity::route('/tambah'),
            'edit' => EditLegalEntity::route('/{record}/ubah'),
        ];
    }

    /** @throws ValidationException Penolakan dari Action, ditampilkan di isiannya. */
    public static function save(string $name, LegalEntity $legalEntity = new LegalEntity): LegalEntity
    {
        try {
            return app(SaveLegalEntity::class)->handle($name, $legalEntity);
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        }
    }
}
