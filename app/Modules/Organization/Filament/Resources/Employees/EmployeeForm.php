<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Employees;

use App\Models\User;
use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Core\Contracts\SensitiveValue;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Services\EmployeeDirectory;
use App\Modules\Organization\Services\NameCleaner;
use Carbon\CarbonImmutable;
use Closure;
use Collator;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use ResourceBundle;
use SensitiveParameter;

/** Isian dan ringkasan form tambah karyawan. Langkah dan penyimpanannya ada di CreateEmployee. */
final class EmployeeForm
{
    public const array NUMBERS = [
        'nik' => SensitiveValue::Nik,
        'npwp_number' => SensitiveValue::Npwp,
        'bpjs_health_number' => SensitiveValue::BpjsHealth,
        'bpjs_employment_number' => SensitiveValue::BpjsEmployment,
        'passport_number' => SensitiveValue::Passport,
        'residence_permit_number' => SensitiveValue::ResidencePermit,
    ];

    /** Kode di daftar ICU yang bukan negara: bagian negara lain, gabungan negara, dan kode percobaan. */
    private const array NOT_COUNTRIES = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'ZZ'];

    /** @return list<Component> */
    public static function identity(): array
    {
        $foreign = fn (Get $get): bool => ! in_array($get('nationality'), ['ID', null], true);

        return [
            self::text('name', 'Nama', NameCleaner::clean(...))->required(),
            self::text('employee_number', 'Nomor induk', fn (#[SensitiveParameter] string $value) => NameCleaner::clean($value, 'Nomor induk'))->required(),
            Select::make('nationality')->label('Kewarganegaraan')->required()->default('ID')->selectablePlaceholder(false)->searchable()->live()->options(self::countries(...)),
            self::number('nik')->required(fn (Get $get): bool => $get('nationality') === 'ID')
                ->helperText(fn (Get $get): ?string => $foreign($get) ? 'Boleh menyusul.' : null),
            self::number('passport_number')->required()->visible($foreign),
            self::number('residence_permit_number')->required()->visible($foreign),
            DatePicker::make('residence_permit_expires_on')->label('Izin tinggal berlaku sampai')->required()->visible($foreign),
            self::number('npwp_number')->helperText('Hanya diisi bila NPWP-nya bukan NIK.'),
            self::number('bpjs_health_number')->helperText('Boleh menyusul.'),
            self::number('bpjs_employment_number')->helperText('Boleh menyusul.'),
        ];
    }

    /** @return list<Component> */
    public static function placement(): array
    {
        $unit = fn (string $name, string $label, Closure $query): Select => Select::make($name)->label($label)->required()->searchable()
            ->disabled(fn (Get $get): bool => blank($get('legal_entity_id')))
            ->options(fn (Get $get): array => $query((int) $get('legal_entity_id'))->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all());
        // Hanya yang penandanya aktif di badan hukum itu.
        $marked = fn (int $legalEntityId): Closure => fn (Builder $query): Builder => $query->where('legal_entities.id', $legalEntityId);

        return [
            DatePicker::make('effective_from')->label('Tanggal mulai')->required()->live()
                ->helperText('Karyawan tercatat onboarding mulai tanggal ini.')
                ->afterStateUpdated(fn (Get $get, Set $set) => self::managerLabel($get) === null ? $set('manager_id', null) : null),
            Select::make('legal_entity_id')->label('Badan hukum')->required()->live()
                ->options(fn (): array => LegalEntity::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->afterStateUpdated(function (Set $set): void {
                    foreach (['branch_id', 'department_id', 'position_id'] as $dependent) {
                        $set($dependent, null);
                    }
                }),
            $unit('branch_id', 'Cabang', fn (int $id): Builder => Branch::query()->where('legal_entity_id', $id)),
            $unit('department_id', 'Departemen', fn (int $id): Builder => Department::query()->whereHas('legalEntities', $marked($id))),
            $unit('position_id', 'Jabatan', fn (int $id): Builder => Position::query()->whereHas('legalEntities', $marked($id))),
            Select::make('manager_id')->label('Atasan')->required()->searchable()
                ->hidden(fn (Get $get): bool => (bool) $get('without_manager'))
                ->disabled(fn (Get $get): bool => self::date($get) === null)
                ->helperText('Cari nama atau nomor induk. Yang tampil hanya karyawan yang bekerja pada tanggal mulai dan boleh Anda lihat.')
                ->getSearchResultsUsing(function (string $search, Get $get): array {
                    $pattern = '%'.addcslashes($search, '%_\\').'%';

                    return self::managers($get, fn (Builder $query) => $query->where(
                        fn (Builder $query) => $query->whereLike('name', $pattern)->orWhereLike('employee_number', $pattern)));
                })
                ->getOptionLabelUsing(self::managerLabel(...)),
            Checkbox::make('without_manager')->label('Tanpa atasan, misalnya pimpinan puncak')->live(),
        ];
    }

    /** @return list<Component> */
    public static function summary(): array
    {
        $entry = fn (string $name, string $label, Closure $state): TextEntry => TextEntry::make("summary_{$name}")->label($label)->state($state)->placeholder('Belum diisi');
        $unit = fn (string $name, string $label, string $model): TextEntry => $entry($name, $label, fn (Get $get): ?string => $model::query()->whereKey((int) $get($name))->value('name'));
        $numbers = [];

        foreach (self::NUMBERS as $name => $type) {
            $numbers[] = $entry($name, $type->label(), fn (Get $get): ?string => self::mask($type, $get($name)))
                ->visible(fn (Get $get): bool => $get('nationality') !== 'ID' || ! in_array($type, [SensitiveValue::Passport, SensitiveValue::ResidencePermit], true));
        }

        return [
            Section::make('Identitas')->columns(3)->schema([
                $entry('name', 'Nama', fn (Get $get): mixed => $get('name')),
                $entry('employee_number', 'Nomor induk', fn (Get $get): mixed => $get('employee_number')),
                $entry('nationality', 'Kewarganegaraan', fn (Get $get): ?string => self::countries()[$get->string('nationality')] ?? null),
                ...$numbers,
                $entry('residence_permit_expires_on', 'Izin tinggal berlaku sampai', fn (Get $get): mixed => $get('residence_permit_expires_on'))
                    ->date('j M Y')->visible(fn (Get $get): bool => $get('nationality') !== 'ID'),
            ]),
            Section::make('Pekerjaan')->columns(3)->schema([
                $entry('status', 'Status', fn (): string => AssignmentStatus::Onboarding->label())->badge()->color(EmployeeResource::statusColor(AssignmentStatus::Onboarding)),
                $entry('effective_from', 'Tanggal mulai', self::date(...))->date('j M Y'),
                $unit('legal_entity_id', 'Badan hukum', LegalEntity::class),
                $unit('branch_id', 'Cabang', Branch::class),
                $unit('department_id', 'Departemen', Department::class),
                $unit('position_id', 'Jabatan', Position::class),
                $entry('manager_id', 'Atasan', fn (Get $get): ?string => $get('without_manager') ? 'Tanpa atasan' : self::managerLabel($get)),
            ]),
        ];
    }

    /** Tanpa saran browser, supaya nama dan nomor orang tidak tersimpan di riwayat isian komputer HR. */
    private static function text(string $name, string $label, Closure $check): TextInput
    {
        return TextInput::make($name)->label($label)->autocomplete(false)
            ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($check): void {
                try {
                    $check($value);
                } catch (NameRejected|InvalidSensitiveValue $exception) {
                    $fail($exception->getMessage());
                }
            });
    }

    private static function number(string $name): TextInput
    {
        return self::text($name, self::NUMBERS[$name]->label(), self::NUMBERS[$name]->normalize(...));
    }

    /** Paling banyak empat digit terakhir, dan tidak lebih dari sepertiganya, supaya nomor paspor yang pendek tetap tersamar. */
    private static function mask(SensitiveValue $type, #[SensitiveParameter] mixed $value): ?string
    {
        $number = $type->normalizeForSearch($value);

        return $number === null ? null : '••••••••'.substr($number, -min(4, intdiv(strlen($number), 3)));
    }

    private static function date(Get $get): ?CarbonImmutable
    {
        $value = $get('effective_from');

        return is_string($value) && CarbonImmutable::canBeCreatedFromFormat($value, 'Y-m-d') ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : null;
    }

    /** Lewat daftar yang sama dengan pencariannya, supaya id yang diubah di browser tidak menampilkan nama orang yang tidak boleh dilihat. */
    private static function managerLabel(Get $get): ?string
    {
        $id = (int) $get('manager_id');

        return self::managers($get, fn (Builder $query) => $query->whereKey($id))[$id] ?? null;
    }

    /**
     * @param  Closure(Builder<Employee>): mixed  $filter
     * @return array<int, string> Paling banyak 50, karena pengguna tinggal mengetik lebih lengkap.
     */
    private static function managers(Get $get, Closure $filter): array
    {
        $date = self::date($get);

        if ($date === null) {
            return [];
        }

        /** @var User $user */
        $user = Auth::user();

        return app(EmployeeDirectory::class)->listFor($user, $date)->whereIn('status', [AssignmentStatus::Onboarding, AssignmentStatus::Active])
            ->tap($filter)->orderBy('name')->limit(50)->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => "{$employee->name} ({$employee->employee_number}), {$employee->getAttribute('position_name')}"])->all();
    }

    /** @return array<string, string> Kode negara dua huruf dan namanya, urut abjad. */
    private static function countries(): array
    {
        $names = array_filter(
            iterator_to_array(ResourceBundle::create('id', 'ICUDATA-region')['Countries']),
            fn (string $code): bool => preg_match('/\A[A-Z]{2}\z/', $code) === 1 && ! in_array($code, self::NOT_COUNTRIES, true),
            ARRAY_FILTER_USE_KEY,
        );
        new Collator('id')->asort($names);

        return $names;
    }
}
