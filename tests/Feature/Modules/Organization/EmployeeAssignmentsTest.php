<?php

use App\Modules\Organization\Contracts\AssignmentSnapshot;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Contracts\PositionGradeEntry;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;

/** Tengah malam UTC, seperti yang dikembalikan layanan. */
function hariUtc(string $tanggal): DateTimeImmutable
{
    return new DateTimeImmutable($tanggal, new DateTimeZone('UTC'));
}

/** Satu nilai dari penempatan $this->orang pada beberapa tanggal, atau 'tidak bekerja'. */
function bacaPenempatan(Closure $nilai, string ...$tanggal): array
{
    return array_map(function (string $hari) use ($nilai) {
        $isi = app(EmployeeAssignments::class)->on(test()->orang->id, hariUtc($hari));

        return $isi === null ? 'tidak bekerja' : $nilai($isi);
    }, $tanggal);
}

beforeEach(function () {
    $this->orang = Employee::factory()->create();
    $this->tempatkan = fn (string $tanggal, array $isi = [], string $bentuk = 'onboarding', ?Employee $siapa = null) => EmployeeAssignment::factory()
        ->{$bentuk}()->create(['employee_id' => $siapa ?? $this->orang, 'effective_from' => $tanggal, ...$isi]);
    $this->id = fn (AssignmentSnapshot $isi): int => $isi->assignmentId;
    $this->sampai = fn (AssignmentSnapshot $isi): ?string => $isi->effectiveThrough?->format('Y-m-d');
    $this->atasan = fn (AssignmentSnapshot $isi): ?int => $isi->managerId;
    $this->golongan = fn (AssignmentSnapshot $isi): ?int => $isi->grade?->rank;
});

it('membaca penempatan sehari sebelum, tepat di hari, dan sehari sesudah pergantian', function () {
    $satu = ($this->tempatkan)('2027-01-01')->id;
    $dua = ($this->tempatkan)('2027-06-01', ['status' => AssignmentStatus::Active])->id;

    expect(bacaPenempatan($this->id, '2026-12-31', '2027-01-01', '2027-01-02'))->toBe(['tidak bekerja', $satu, $satu])
        ->and(bacaPenempatan($this->id, '2027-05-31', '2027-06-01', '2027-06-02', '2099-12-31'))->toBe([$satu, $dua, $dua, $dua])
        ->and(bacaPenempatan(fn ($isi) => $isi->status, '2027-05-31', '2027-06-01'))->toBe([AssignmentStatus::Onboarding, AssignmentStatus::Active])
        ->and(bacaPenempatan(fn ($isi) => $isi->effectiveFrom, '2027-05-31', '2027-06-02'))->toEqual([hariUtc('2027-01-01'), hariUtc('2027-06-01')])
        // Tanggal akhirnya masih termasuk.
        ->and(bacaPenempatan($this->sampai, '2027-01-01', '2027-05-31', '2027-06-01'))->toBe(['2027-05-31', '2027-05-31', null]);
});

it('mengisi seluruh data, dan memakai golongan jabatan asli selama penugasan sementara', function () {
    $atasan = ($this->tempatkan)('2027-01-01', siapa: Employee::factory()->create())->employee_id;
    $baris = ($this->tempatkan)('2027-02-01', ['manager_id' => $atasan, 'status' => AssignmentStatus::Active], 'temporary');
    ($this->tempatkan)('2027-03-01');
    $golongan = PositionGrade::query()->where('position_id', $baris->original_position_id)->sole()->job_grade_id;

    expect(app(EmployeeAssignments::class)->on($this->orang->id, hariUtc('2027-02-10')))->toEqual(new AssignmentSnapshot(
        $baris->id,
        AssignmentStatus::Active,
        $baris->legal_entity_id, LegalEntity::query()->find($baris->legal_entity_id)->name,
        $baris->branch_id, Branch::query()->find($baris->branch_id)->name,
        $baris->department_id, Department::query()->find($baris->department_id)->name,
        $baris->position_id, Position::query()->find($baris->position_id)->name,
        $atasan,
        new PositionGradeEntry($golongan, JobGrade::query()->find($golongan)->name, JobGrade::query()->find($golongan)->rank, hariUtc('2027-01-01')),
        hariUtc('2027-02-01'),
        hariUtc('2027-02-28'),
    ));
});

it('membaca golongan pada tanggal yang ditanyakan, bukan pada tanggal mulai penempatannya', function () {
    // Golongan pertamanya baru berlaku 1 Februari, sesudah penempatannya mulai.
    $jabatan = PositionGrade::factory()->for(JobGrade::factory()->state(['rank' => 1]))->create(['effective_from' => '2027-02-01'])->position_id;
    $gol = fn (int $urutan, string $tanggal) => PositionGrade::factory()->for(JobGrade::factory()->state(['rank' => $urutan]))
        ->create(['position_id' => $jabatan, 'effective_from' => $tanggal]);
    $gol(2, '2027-06-01');
    $gol(3, '2027-04-01')->forceFill(['voided_at' => now()])->save();
    $dipakai = LegalEntityPosition::factory()->create(['position_id' => $jabatan]);
    ($this->tempatkan)('2027-01-01', ['legal_entity_id' => $dipakai->legal_entity_id, 'position_id' => $jabatan]);

    expect(bacaPenempatan($this->golongan, '2027-01-31', '2027-02-01', '2027-02-02', '2027-05-31', '2027-06-01', '2027-06-02'))
        ->toBe([null, 1, 1, 1, 2, 2]);
});

it('tidak pernah membaca baris yang dibatalkan', function () {
    ($this->tempatkan)('2026-12-01', bentuk: 'voided');
    $satu = ($this->tempatkan)('2027-01-01')->id;
    ($this->tempatkan)('2027-01-01', bentuk: 'voided');
    ($this->tempatkan)('2027-02-01', bentuk: 'voided');
    ($this->tempatkan)('2027-03-01', ['voided_at' => now()], 'exited');

    expect(bacaPenempatan($this->id, '2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01'))->toBe(['tidak bekerja', $satu, $satu, $satu])
        ->and(bacaPenempatan($this->sampai, '2027-01-01'))->toBe([null]);
});

it('menghasilkan null untuk yang keluar atau batal bergabung, sampai ia masuk lagi', function (string $berhenti) {
    $satu = ($this->tempatkan)('2027-01-01')->id;
    ($this->tempatkan)('2027-03-01', bentuk: $berhenti);
    $lagi = ($this->tempatkan)('2027-05-01')->id;

    expect(bacaPenempatan($this->id, '2027-02-28', '2027-03-01', '2027-03-02', '2027-04-30', '2027-05-01'))
        ->toBe([$satu, 'tidak bekerja', 'tidak bekerja', 'tidak bekerja', $lagi])
        ->and(bacaPenempatan($this->sampai, '2027-02-28', '2027-05-01'))->toBe(['2027-02-28', null]);
})->with(['exited', 'didNotJoin']);

it('mengosongkan atasan yang tidak bekerja pada tanggal yang ditanyakan', function (string $berhenti) {
    $atasan = Employee::factory()->create();
    ($this->tempatkan)('2027-01-01', ['manager_id' => $atasan->id]);
    ($this->tempatkan)('2027-02-01', siapa: $atasan);
    ($this->tempatkan)('2027-03-01', bentuk: $berhenti, siapa: $atasan);
    ($this->tempatkan)('2027-04-01', ['voided_at' => now()], siapa: $atasan);
    ($this->tempatkan)('2027-05-01', siapa: $atasan);

    expect(bacaPenempatan($this->atasan, '2027-01-31', '2027-02-01', '2027-02-28', '2027-03-01', '2027-04-30', '2027-05-01'))
        ->toBe([null, $atasan->id, $atasan->id, null, null, $atasan->id]);
})->with(['exited', 'didNotJoin']);

it('membaca banyak orang dengan satu query, dan membedakan yang tidak bekerja dari yang tidak ada', function () {
    $baris = collect(range(1, 5))->map(fn () => ($this->tempatkan)('2027-01-01', siapa: Employee::factory()->create()));
    $belum = ($this->tempatkan)('2027-01-02')->employee_id;
    $kosong = Employee::factory()->create()->id;
    $layanan = app(EmployeeAssignments::class);
    $tanggal = hariUtc('2027-01-01');
    DB::enableQueryLog();

    $hasil = $layanan->forMany([$belum, ...$baris->pluck('employee_id'), $kosong, $kosong], $tanggal);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(array_map(fn (?AssignmentSnapshot $isi): ?int => $isi?->assignmentId, $hasil))
        ->toEqual($baris->pluck('id', 'employee_id')->all() + [$belum => null, $kosong => null])
        ->and($layanan->forMany([], $tanggal))->toBe([])
        ->and(fn () => $layanan->forMany([$belum, 0], $tanggal))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0')
        ->and(fn () => $layanan->on(0, $tanggal))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0');
});

it('memakai tanggal yang tertulis di objek, dan menolak tanggal yang membawa jam', function () {
    $id = ($this->tempatkan)('2027-01-01')->id;
    $layanan = app(EmployeeAssignments::class);
    // Tengah malam 1 Januari WIB masih 31 Desember di UTC.
    $wib = new DateTimeImmutable('2027-01-01', new DateTimeZone('Asia/Jakarta'));

    expect($layanan->on($this->orang->id, $wib)?->assignmentId)->toBe($id)
        ->and(fn () => $layanan->on($this->orang->id, $wib->setTimezone(new DateTimeZone('UTC'))))
        ->toThrow(InvalidArgumentException::class, 'Tanggal berlaku tidak boleh membawa jam: 2026-12-31 17:00:00');
});
