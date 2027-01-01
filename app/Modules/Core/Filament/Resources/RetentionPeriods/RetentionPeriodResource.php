<?php

declare(strict_types=1);

namespace App\Modules\Core\Filament\Resources\RetentionPeriods;

use App\Models\User;
use App\Modules\Core\Actions\SaveRetentionPeriod;
use App\Modules\Core\Contracts\RetentionType;
use App\Modules\Core\Filament\Resources\RetentionPeriods\Pages\CreateRetentionPeriod;
use App\Modules\Core\Filament\Resources\RetentionPeriods\Pages\ListRetentionPeriods;
use App\Modules\Core\Models\RetentionPeriod;
use App\Modules\Core\Services\RetainedDataTypes;
use App\Modules\Core\Services\RetentionDates;
use App\Modules\Core\Services\RetentionPeriods;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Masa simpan tiap jenis data. Catatannya hanya bisa ditambah, jadi tidak ada halaman ubah. */
final class RetentionPeriodResource extends Resource
{
    private const string IN_FORCE = 'Berlaku';

    private const string UPCOMING = 'Belum berlaku';

    private const string REPLACED = 'Diganti';

    protected static ?string $model = RetentionPeriod::class;

    protected static ?string $slug = 'masa-simpan';

    protected static ?string $modelLabel = 'masa simpan data';

    protected static ?string $pluralModelLabel = 'masa simpan data';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('data_type')->label('Jenis data')->required()->live()
                ->options(fn (): array => array_map(fn (RetentionType $type): string => $type->label(), self::types()))
                ->helperText(self::explain(...)),
            // Batas atasnya hanya menangkap salah ketik, bukan kebijakan.
            TextInput::make('months')->label('Lama simpan')->suffix('bulan')->required()->integer()->minValue(1)->maxValue(1200)
                ->validationMessages(array_fill_keys(['integer', 'min', 'max'], 'Lama simpan harus berupa bilangan bulat dari 1 sampai 1.200 bulan.')),
            DatePicker::make('effective_from')->label('Berlaku mulai')->required()
                ->default(fn (): string => SaveRetentionPeriod::earliestReduction()->format('Y-m-d'))
                ->helperText('Masa simpan yang baru diisi atau dipendekkan menunggu tujuh hari. Yang diperpanjang boleh berlaku hari ini.'),
            TextInput::make('policy_reference')->label('Rujukan dokumen kebijakan')->required()->trim()->maxLength(255)
                ->helperText('Judul atau nomor dokumennya, tanpa nama orang. Catatan ini tidak bisa diubah atau dihapus.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => app(RetentionPeriods::class)->markReplaced($query)->with('recorder'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('data_type')->orderByDesc('effective_from')->orderByDesc('id'))
            ->columns([
                TextColumn::make('data_type')->label('Jenis data')
                    ->formatStateUsing(fn (string $state): string => isset(self::types()[$state]) ? self::types()[$state]->label() : 'Tidak terdaftar lagi')
                    ->description(fn (RetentionPeriod $record): string => $record->data_type),
                TextColumn::make('months')->label('Lama simpan')->suffix(' bulan'),
                TextColumn::make('effective_from')->label('Berlaku mulai')->date('j F Y'),
                TextColumn::make('status')->label('Status')->badge()->state(self::status(...))
                    ->color(fn (string $state): string => match ($state) {
                        self::IN_FORCE => 'success',
                        self::UPCOMING => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('policy_reference')->label('Rujukan dokumen kebijakan')->wrap(),
                TextColumn::make('recorder_id')->label('Dicatat oleh')
                    ->formatStateUsing(fn (RetentionPeriod $record): string => $record->recorder instanceof User ? $record->recorder->name : 'Akun sudah dihapus')
                    ->description(fn (RetentionPeriod $record): string => "ID {$record->recorder_id}"),
                TextColumn::make('created_at')->label('Dicatat pada')->dateTime('j M Y H:i T', 'Asia/Jakarta'),
            ])
            ->emptyStateHeading('Belum ada masa simpan')
            ->emptyStateDescription(fn (): string => self::types() === []
                ? 'Belum ada modul yang mendaftarkan datanya, jadi belum ada yang bisa diatur di sini.'
                : 'Tidak ada data yang dihapus sebelum masa simpannya diisi.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRetentionPeriods::route('/'),
            'create' => CreateRetentionPeriod::route('/tambah'),
        ];
    }

    /** @return array<string, RetentionType> Folder modul hanya dipindai sekali untuk satu halaman. */
    public static function types(): array
    {
        return once(fn (): array => app(RetainedDataTypes::class)->all());
    }

    private static function explain(?string $state): ?string
    {
        $type = self::types()[$state] ?? null;

        if ($type === null) {
            return null;
        }

        $months = app(RetentionPeriods::class)->monthsOn($type->type(), RetentionDates::today());

        return "Masa simpan dihitung {$type->startDescription()}. "
            .($months === null ? 'Belum ada yang berlaku hari ini, jadi datanya tidak dihapus.' : "Yang berlaku hari ini {$months} bulan.");
    }

    private static function status(RetentionPeriod $record): string
    {
        return match (true) {
            (bool) $record->getAttribute('is_replaced') => self::REPLACED,
            $record->effective_from->greaterThan(RetentionDates::today()) => self::UPCOMING,
            default => self::IN_FORCE,
        };
    }
}
