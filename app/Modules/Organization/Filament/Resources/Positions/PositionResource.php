<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Positions;

use App\Modules\Organization\Actions\ChangeLegalEntityMarks;
use App\Modules\Organization\Actions\SavePosition;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\LegalEntityMarks;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Filament\Resources\Positions\Pages\CreatePosition;
use App\Modules\Organization\Filament\Resources\Positions\Pages\EditPosition;
use App\Modules\Organization\Filament\Resources\Positions\Pages\ListPositions;
use App\Modules\Organization\Filament\Resources\Positions\RelationManagers\GradesRelationManager;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class PositionResource extends Resource
{
    protected static ?string $model = Position::class;

    protected static ?string $slug = 'jabatan';

    protected static ?string $modelLabel = 'jabatan';

    protected static ?string $pluralModelLabel = 'jabatan';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama')->required(),
            Select::make('job_grade_id')->label('Golongan')->required()->visibleOn('create')
                ->options(fn (): array => JobGrade::query()->where('is_active', true)->orderByDesc('rank')->pluck('name', 'id')->all()),
            DatePicker::make('effective_from')->label('Golongan berlaku mulai')->required()->visibleOn('create')
                ->helperText('Sebelum tanggal ini jabatannya belum bisa dipakai di penempatan karyawan.'),
            LegalEntityMarks::field(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('grade')->label('Golongan sekarang')->placeholder('Belum berlaku')
                    ->state(fn (Position $record, ListPositions $livewire): ?string => $livewire->currentGradeName($record)),
                TextColumn::make('legalEntities.name')->label('Dipakai di')->badge()->color('gray')->placeholder('Belum dipakai'),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getRelations(): array
    {
        return [GradesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPositions::route('/'),
            'create' => CreatePosition::route('/tambah'),
            'edit' => EditPosition::route('/{record}/ubah'),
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
    public static function save(string $name, array $before, array $after, Position $position): Position
    {
        try {
            $saved = app(SavePosition::class)->handle($name, $position);
            app(ChangeLegalEntityMarks::class)->handle($saved, $before, $after);

            return $saved;
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        } catch (MasterDataRejected $exception) {
            throw ValidationException::withMessages(['data.legal_entity_ids' => $exception->getMessage()]);
        }
    }
}
