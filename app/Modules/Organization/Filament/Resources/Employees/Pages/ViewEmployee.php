<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Employees\Pages;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Events\EmployeePageBuilding;
use App\Modules\Organization\Filament\Resources\Employees\EmployeeResource;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\PlacementHistory;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/** @extends ViewRecord<Employee> */
final class ViewEmployee extends ViewRecord
{
    protected static string $resource = EmployeeResource::class;

    public function mount(int|string $record): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount($record);
        app(AccessLogger::class)->record($this->viewer(), AccessAction::View, $this->getRecord());
    }

    public function infolist(Schema $schema): Schema
    {
        $employee = $this->getRecord();
        $history = app(PlacementHistory::class)->of($employee);
        $page = new EmployeePageBuilding($employee, $this->viewer());
        event($page);

        return $schema->columns(1)->components([
            $this->summary($employee, $history),
            $this->history($history),
            ...$page->sections(),
        ]);
    }

    /** @param  list<array<string, mixed>>  $history */
    private function summary(Employee $employee, array $history): Section
    {
        $current = array_find($history, fn (array $row): bool => $row['is_current']) ?? [];
        $unit = fn (string $key, string $label): TextEntry => TextEntry::make("current_{$key}")->label($label)->state($current[$key] ?? null)->placeholder('-');

        return Section::make('Data karyawan')->description('Menurut penempatan yang berlaku hari ini.')->columns(3)->schema([
            TextEntry::make('name')->label('Nama'),
            TextEntry::make('employee_number')->label('Nomor induk'),
            $this->status('current_status')->state($current['status'] ?? null)->placeholder('Belum berlaku'),
            $unit('position', 'Jabatan'),
            $unit('department', 'Departemen'),
            $unit('manager', 'Atasan'),
            $unit('branch', 'Cabang'),
            $unit('legal_entity', 'Badan hukum'),
        ]);
    }

    /** @param  list<array<string, mixed>>  $history */
    private function history(array $history): Section
    {
        // Yang disetujui untuk dilihat atasan hanya penempatannya, jadi alasannya tidak ikut tampil.
        $columns = ['from' => 'Mulai', 'through' => 'Sampai', 'status' => 'Status', 'position' => 'Jabatan', 'department' => 'Departemen', 'branch' => 'Cabang',
            'legal_entity' => 'Badan hukum', 'manager' => 'Atasan', ...(EmployeeResource::seesEveryone() ? ['reason' => 'Alasan'] : [])];

        return Section::make('Riwayat penempatan')->schema([
            RepeatableEntry::make('history')->hiddenLabel()->placeholder('Belum ada penempatan.')->state($history)
                ->table(array_map(TableColumn::make(...), array_values($columns)))
                // Labelnya tampil di layar sempit, karena di sana kepala tabelnya tersembunyi.
                ->schema(array_map(fn (string $name, string $label): TextEntry => match ($name) {
                    'from', 'through' => TextEntry::make($name)->label($label)->date('j M Y')->placeholder('-'),
                    'status' => $this->status($name),
                    default => TextEntry::make($name)->label($label)->placeholder('-'),
                }, array_keys($columns), $columns)),
        ]);
    }

    private function status(string $name): TextEntry
    {
        return TextEntry::make($name)->label('Status')->badge()
            ->formatStateUsing(fn (AssignmentStatus $state): string => $state->label())
            ->color(fn (?AssignmentStatus $state): string => EmployeeResource::statusColor($state));
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
