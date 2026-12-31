<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Positions\RelationManagers;

use App\Modules\Organization\Actions\SetPositionGrade;
use App\Modules\Organization\Exceptions\GradeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use App\Modules\Organization\Services\EffectiveDate;
use App\Modules\Organization\Services\PositionGradeRange;
use Carbon\CarbonImmutable;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/** Riwayat golongan di halaman ubah jabatan. */
final class GradesRelationManager extends RelationManager
{
    protected static string $relationship = 'grades';

    protected static ?string $title = 'Riwayat golongan';

    protected static bool $isLazy = false;

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('job_grade_id')->label('Golongan')->required()
                ->options(fn (): array => JobGrade::query()->where('is_active', true)->orderByDesc('rank')->pluck('name', 'id')->all()),
            DatePicker::make('effective_from')->label('Berlaku mulai')->required()->live(),
            // Rentangnya menjadi nilai pilihannya, jadi persetujuan lama ditolak bila tanggalnya diganti atau orang lain menambah
            // perubahan. Radio dan bukan centang, supaya persetujuan baru menggantikan yang lama.
            Radio::make('confirmed_range')->label('Berlaku mundur')->required()
                ->visible(fn (Get $get): bool => $this->isBackdated($get('effective_from')))
                ->options(fn (Get $get): array => $this->rangeOption($get('effective_from')))
                ->validationMessages(['required' => 'Periksa rentang tanggalnya, lalu setujui.', 'in' => 'Rentang tanggalnya berubah. Periksa lagi, lalu setujui.']),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('perubahan golongan')
            ->defaultSort('effective_from', 'desc')
            ->columns([
                TextColumn::make('effective_from')->label('Berlaku mulai')->date('j F Y')->sortable(),
                TextColumn::make('jobGrade.name')->label('Golongan'),
                TextColumn::make('voided_at')->label('Catatan')->formatStateUsing(fn (): string => 'Dibatalkan')->badge()->color('gray'),
            ])
            ->headerActions([
                CreateAction::make()->label('Tambah perubahan golongan')->createAnother(false)->using($this->save(...)),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException Penolakan dari Action, ditampilkan di isiannya.
     */
    private function save(array $data, CreateAction $action): PositionGrade
    {
        $form = "mountedActions.{$action->getNestingIndex()}.data";

        try {
            return app(SetPositionGrade::class)->handle(
                $this->position(), JobGrade::query()->findOrFail($data['job_grade_id']), new CarbonImmutable($data['effective_from']),
            );
        } catch (GradeRejected $exception) {
            throw ValidationException::withMessages(["{$form}.effective_from" => $exception->getMessage()]);
        } catch (MasterDataRejected $exception) {
            throw ValidationException::withMessages(["{$form}.job_grade_id" => $exception->getMessage()]);
        }
    }

    private function isBackdated(?string $date): bool
    {
        return $date !== null && $date < EffectiveDate::day(EffectiveDate::today());
    }

    /** @return array<string, string> Rentangnya, dan kalimat yang disetujui pengguna. */
    private function rangeOption(?string $date): array
    {
        if ($date === null) {
            return [];
        }

        $from = new CarbonImmutable($date);
        $through = PositionGradeRange::through($this->position(), $from);
        $until = $through === null
            ? 'dan seterusnya, karena tidak ada perubahan berikutnya'
            : 'sampai '.$through->translatedFormat('j F Y').' saja, karena sesudah itu sudah ada perubahan lain';

        return ["{$date}/{$through?->format('Y-m-d')}" => 'Berlaku mulai '.$from->translatedFormat('j F Y')." {$until}. Saya sudah memeriksa rentangnya."];
    }

    private function position(): Position
    {
        /** @var Position */
        return $this->getOwnerRecord();
    }
}
