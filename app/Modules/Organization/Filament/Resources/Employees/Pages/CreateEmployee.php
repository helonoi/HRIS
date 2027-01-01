<?php

declare(strict_types=1);

namespace App\Modules\Organization\Filament\Resources\Employees\Pages;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Organization\Actions\RegisterEmployee;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Exceptions\EmployeeRejected;
use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Filament\Resources\Employees\EmployeeForm;
use App\Modules\Organization\Filament\Resources\Employees\EmployeeResource;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\Position;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** @extends CreateRecord<Employee> */
final class CreateEmployee extends CreateRecord
{
    use HasWizard;

    protected static string $resource = EmployeeResource::class;

    protected static ?string $title = 'Tambah Karyawan';

    protected static ?string $breadcrumb = 'Tambah';

    protected static bool $canCreateAnother = false;

    public function mount(): void
    {
        // Filament baru memeriksanya sesudah mount(), sehingga yang ditolak pun ikut tercatat.
        self::authorizeResourceAccess();
        parent::mount();
        // Dicatat seperti membuka daftar, karena pencarian atasannya menampilkan nama dan nomor induk.
        app(AccessLogger::class)->record($this->recorder(), AccessAction::View, Employee::class);
    }

    /** @return list<Step> */
    #[Unexposed]
    public function getSteps(): array
    {
        return [
            Step::make('Identitas')->columns(2)->schema(EmployeeForm::identity())->afterValidation(function (): void {
                $data = $this->form->getStateSnapshot();
                self::rejectInField(fn () => app(RegisterEmployee::class)->checkIdentity($data['employee_number'], $data['name'], self::numbers($data)));
            }),
            Step::make('Pekerjaan')->columns(2)->schema(EmployeeForm::placement())->afterValidation(function (): void {
                // Golongan jabatan dan atasannya diperiksa dengan aturan penyimpanan, karena memang disimpan lalu dibatalkan.
                DB::beginTransaction();

                try {
                    $this->register($this->form->getStateSnapshot());
                } finally {
                    DB::rollBack();
                }
            }),
            Step::make('Ringkasan')->description('Periksa sebelum disimpan')->schema(EmployeeForm::summary()),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(#[SensitiveParameter] array $data): Employee
    {
        try {
            $id = $this->register($data);
        } catch (ValidationException $exception) {
            // Filament hanya mengirimnya untuk penolakan dari form-nya sendiri. Tanpa ini, pesannya tersembunyi di langkah sebelumnya.
            $this->dispatch('form-validation-error', livewireId: $this->getId());

            throw $exception;
        }

        return Employee::query()->select('id')->findOrFail($id);
    }

    protected function getSubmitFormAction(): Action
    {
        return parent::getSubmitFormAction()->label('Simpan karyawan');
    }

    protected function getCreatedNotificationTitle(): string
    {
        return 'Karyawan tersimpan dengan status onboarding';
    }

    /** @param  array<string, mixed>  $data */
    private function register(#[SensitiveParameter] array $data): int
    {
        return self::rejectInField(fn (): int => app(RegisterEmployee::class)->handle(
            $data['employee_number'], $data['name'], self::numbers($data), new CarbonImmutable($data['effective_from']),
            LegalEntity::query()->findOrFail($data['legal_entity_id']), Branch::query()->findOrFail($data['branch_id']),
            Department::query()->findOrFail($data['department_id']), Position::query()->findOrFail($data['position_id']), $this->recorder(),
            $data['without_manager'] ? ManagerOption::None : Employee::query()->select('id')->findOrFail($data['manager_id']),
        ));
    }

    /**
     * Yang tidak tampil di form, misalnya paspor milik WNI, tidak ada di $data, jadi tidak ikut tersimpan.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, ?string>
     */
    private static function numbers(#[SensitiveParameter] array $data): array
    {
        return array_intersect_key($data, EmployeeForm::NUMBERS + ['nationality' => true, 'residence_permit_expires_on' => true]);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     *
     * @throws ValidationException Penolakan dari Action, ditampilkan di isiannya. Form-nya kembali ke langkah isian itu.
     */
    private static function rejectInField(Closure $save): mixed
    {
        try {
            return $save();
        } catch (NameRejected|EmployeeRejected|AssignmentRejected|MasterDataRejected $exception) {
            $field = match (true) {
                $exception instanceof EmployeeRejected => $exception->column ?? 'employee_number',
                $exception instanceof NameRejected => 'name',
                $exception instanceof AssignmentRejected => 'effective_from',
                $exception instanceof MasterDataRejected => 'legal_entity_id',
            };

            throw ValidationException::withMessages(["data.{$field}" => $exception->getMessage()]);
        }
    }

    private function recorder(): User
    {
        /** @var User */
        return Auth::user();
    }
}
