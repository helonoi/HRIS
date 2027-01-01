<?php

declare(strict_types=1);

namespace App\Modules\Core\Filament\Resources\Audits;

use App\Models\User;
use App\Modules\Core\Filament\Resources\Audits\Pages\ListAudits;
use App\Modules\Core\Models\Audit;
use App\Modules\Core\Services\AuditMask;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Riwayat perubahan data, hanya untuk dibaca. Nilai sensitif sudah disamarkan sebelum disimpan di `audits`. */
final class AuditResource extends Resource
{
    /** Satu zona untuk semua baris, karena catatannya bisa berasal dari cabang mana pun. */
    private const string TIME_ZONE = 'Asia/Jakarta';

    private const string TIME_FORMAT = 'j M Y H:i:s T';

    private const string DELETED_ACTOR = 'Akun sudah dihapus';

    /** Model yang tidak punya halaman sendiri. Yang punya memakai nama di halamannya. */
    private const array TYPE_LABELS = [
        'Employee' => 'Karyawan',
        'EmployeeAssignment' => 'Penempatan karyawan',
        'PositionGrade' => 'Golongan jabatan',
        'LegalEntityDepartment' => 'Departemen badan hukum',
        'LegalEntityPosition' => 'Jabatan badan hukum',
    ];

    protected static ?string $model = Audit::class;

    protected static ?string $slug = 'riwayat-perubahan';

    protected static ?string $modelLabel = 'riwayat perubahan';

    protected static ?string $pluralModelLabel = 'riwayat perubahan';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Waktu')->dateTime(self::TIME_FORMAT, self::TIME_ZONE),
                TextColumn::make('user_id')->label('Pelaku')->placeholder('Tanpa login')
                    ->formatStateUsing(fn (Audit $record): string => $record->user instanceof User ? $record->user->name : self::DELETED_ACTOR)
                    ->description(fn (Audit $record): ?string => $record->getAttribute('user_id') === null ? null : "ID {$record->getAttribute('user_id')}"),
                TextColumn::make('auditable_type')->label('Jenis data')
                    ->formatStateUsing(self::typeLabel(...))
                    ->description(fn (Audit $record): string => "ID {$record->auditable_id}"),
                TextColumn::make('event')->label('Kejadian')->formatStateUsing(self::eventLabel(...)),
                self::valuesColumn('old_values')->label('Nilai lama'),
                self::valuesColumn('new_values')->label('Nilai baru'),
            ])
            ->filters([
                Filter::make('tanggal')
                    ->schema([
                        DatePicker::make('dari')->label('Dari tanggal (WIB)'),
                        DatePicker::make('sampai')->label('Sampai tanggal (WIB)'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '>=', self::startOfDay($date)->utc()))
                        ->when($data['sampai'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '<', self::startOfDay($date)->addDay()->utc())))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        'dari' => blank($data['dari'] ?? null) ? null : 'Dari '.self::startOfDay($data['dari'])->translatedFormat('j M Y'),
                        'sampai' => blank($data['sampai'] ?? null) ? null : 'Sampai '.self::startOfDay($data['sampai'])->translatedFormat('j M Y'),
                    ])),
                SelectFilter::make('pelaku')->attribute('user_id')->searchable()->options(self::actors(...)),
                SelectFilter::make('jenis')->label('Jenis data')->attribute('auditable_type')->options(self::types(...)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAudits::route('/')];
    }

    private static function valuesColumn(string $name): TextColumn
    {
        // Data karyawan baru mencatat belasan kolom sekaligus.
        return TextColumn::make($name)->placeholder('-')->wrap()->listWithLineBreaks()->limitList(5)->expandableLimitedList()
            ->state(fn (Audit $record): array => self::lines($record->getAttribute($name)));
    }

    private static function startOfDay(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, self::TIME_ZONE)->startOfDay();
    }

    /** @return array<int, string> Hanya yang punya catatan, termasuk yang akunnya sudah dihapus. */
    private static function actors(): array
    {
        $ids = Audit::query()->whereNotNull('user_id')->distinct()->pluck('user_id');
        $names = User::query()->whereKey($ids)->pluck('name', 'id');

        // Dengan id, karena dua orang bisa bernama sama.
        return $ids->mapWithKeys(fn (int $id): array => [$id => ($names[$id] ?? self::DELETED_ACTOR)." (ID {$id})"])->sort()->all();
    }

    /** @return array<string, string> */
    private static function types(): array
    {
        return Audit::query()->distinct()->pluck('auditable_type')
            ->mapWithKeys(fn (string $type): array => [$type => self::typeLabel($type)])->sort()->all();
    }

    private static function typeLabel(string $state): string
    {
        $resource = Filament::getModelResource($state);
        $name = class_basename($state);

        return $resource === null ? self::TYPE_LABELS[$name] ?? Str::headline($name) : Str::ucfirst($resource::getModelLabel());
    }

    /** Nama di AuditEvent sudah berbahasa Indonesia, jadi hanya kejadian bawaan paket yang diterjemahkan. */
    private static function eventLabel(string $state): string
    {
        return match ($state) {
            'created' => 'Dibuat',
            'updated' => 'Diubah',
            'deleted' => 'Dihapus',
            'restored' => 'Dipulihkan',
            'attach' => 'Hubungan ditambah',
            'detach' => 'Hubungan dilepas',
            'sync' => 'Hubungan diganti',
            default => Str::ucfirst(str_replace('_', ' ', $state)),
        };
    }

    /**
     * @param  array<string, scalar|null>  $values
     * @return list<string> Satu baris per kolom.
     */
    private static function lines(array $values): array
    {
        return array_map(
            fn (string $name, string|int|float|bool|null $value): string => ($name === AuditMask::MASK ? 'kolom lain' : $name).': '.self::display($value),
            array_keys($values),
            array_values($values),
        );
    }

    private static function display(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === AuditMask::MASK => 'berubah',
            $value === null, $value === '' => 'kosong',
            is_bool($value) => $value ? 'ya' : 'tidak',
            // Kolom waktu tercatat dalam UTC. Tanggal tanpa jam tidak punya zona, jadi dibiarkan.
            preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', (string) $value) === 1 => CarbonImmutable::parse((string) $value, 'UTC')
                ->setTimezone(self::TIME_ZONE)->translatedFormat(self::TIME_FORMAT),
            default => (string) $value,
        };
    }
}
