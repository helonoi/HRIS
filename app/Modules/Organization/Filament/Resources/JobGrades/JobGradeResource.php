<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\JobGrades;

use App\Modules\Organization\Actions\SaveJobGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\CreateJobGrade;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\EditJobGrade;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\ListJobGrades;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Models\JobGrade;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class JobGradeResource extends Resource
{
    protected static ?string $model = JobGrade::class;

    protected static ?string $slug = 'golongan';

    protected static ?string $modelLabel = 'golongan';

    protected static ?string $pluralModelLabel = 'golongan';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama')->required(),
            TextInput::make('rank')->label('Urutan')->required()->integer()
                ->validationMessages(['integer' => 'Urutan harus berupa bilangan bulat.'])
                ->helperText('Angka yang lebih besar berarti golongan lebih tinggi. Urutan tidak punya tanggal berlaku, jadi mengubahnya juga mengubah perbandingan golongan di masa lalu.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('rank', 'desc')
            ->columns([
                TextColumn::make('rank')->label('Urutan')->sortable(),
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobGrades::route('/'),
            'create' => CreateJobGrade::route('/tambah'),
            'edit' => EditJobGrade::route('/{record}/ubah'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException Penolakan dari Action, ditampilkan di isiannya.
     */
    public static function save(array $data, JobGrade $grade = new JobGrade): JobGrade
    {
        try {
            return app(SaveJobGrade::class)->handle($data['name'], (int) $data['rank'], $grade);
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        } catch (GradeRejected $exception) {
            throw ValidationException::withMessages(['data.rank' => $exception->getMessage()]);
        }
    }
}
