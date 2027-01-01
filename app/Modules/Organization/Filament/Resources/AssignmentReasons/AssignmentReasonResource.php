<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\AssignmentReasons;

use App\Modules\Organization\Actions\SaveAssignmentReason;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\CreateAssignmentReason;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\EditAssignmentReason;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\ListAssignmentReasons;
use App\Modules\Organization\Filament\Resources\MasterDataTable;
use App\Modules\Organization\Models\AssignmentReason;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class AssignmentReasonResource extends Resource
{
    protected static ?string $model = AssignmentReason::class;

    protected static ?string $slug = 'alasan-perubahan';

    protected static ?string $modelLabel = 'alasan perubahan';

    protected static ?string $pluralModelLabel = 'alasan perubahan';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    protected static string|UnitEnum|null $navigationGroup = 'Struktur Organisasi';

    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama')->required()
                ->helperText('Jangan menulis kondisi kesehatan atau nama orang. Alasan ini terlihat di riwayat penempatan setiap karyawan yang memakainya.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('kind')->label('Jenis')->state(fn (AssignmentReason $record): string => $record->code === null ? 'Tambahan' : 'Bawaan'),
                MasterDataTable::status(),
            ])
            ->recordActions(MasterDataTable::actions());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAssignmentReasons::route('/'),
            'create' => CreateAssignmentReason::route('/tambah'),
            'edit' => EditAssignmentReason::route('/{record}/ubah'),
        ];
    }

    /** Nama alasan bawaan tetap, karena menggantinya mengubah arti riwayat lama. Menonaktifkannya tidak lewat sini. */
    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return self::isBuiltIn($record) ? Response::deny() : parent::getEditAuthorizationResponse($record);
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return self::isBuiltIn($record) ? Response::deny() : parent::getDeleteAuthorizationResponse($record);
    }

    /** @throws ValidationException Penolakan dari Action, ditampilkan di isiannya. */
    public static function save(string $name, AssignmentReason $reason = new AssignmentReason): AssignmentReason
    {
        try {
            return app(SaveAssignmentReason::class)->handle($name, $reason);
        } catch (NameRejected $exception) {
            throw ValidationException::withMessages(['data.name' => $exception->getMessage()]);
        }
    }

    private static function isBuiltIn(Model $record): bool
    {
        return $record instanceof AssignmentReason && $record->code !== null;
    }
}
