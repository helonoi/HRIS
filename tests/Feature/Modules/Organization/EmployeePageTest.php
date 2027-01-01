<?php

// Semua pengguna, peran, karyawan, dan nomor di sini karangan.

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Events\EmployeePageBuilding;
use App\Modules\Organization\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Services\PlacementHistory;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->travelTo('2027-03-10 12:00:00');
    [$this->unitSatu, $this->unitDua] = [AlatUjiPenempatan::unit(), AlatUjiPenempatan::unit()];

    foreach (['Satu' => $this->unitSatu, 'Dua' => $this->unitDua] as $nama => $unit) {
        foreach (['legalEntity' => 'Badan', 'branch' => 'Cabang', 'department' => 'Departemen', 'position' => 'Jabatan'] as $kunci => $jenis) {
            $unit[$kunci]->forceFill(['name' => "{$jenis} {$nama}"])->save();
        }
    }

    // Direktur membawahi Manajer, lalu Staf. Kerabat bekerja di luar jenjang Manajer.
    [$this->direktur, $this->manajer, $this->staf, $this->kerabat] = array_map(
        fn (string $nama): Employee => Employee::factory()->withNpwp()->create(['name' => "{$nama} Fiktif", 'employee_number' => "F-{$nama}"]), ['Direktur', 'Manajer', 'Staf', 'Kerabat']);
    foreach ([[$this->direktur, null], [$this->manajer, $this->direktur], [$this->staf, $this->manajer], [$this->kerabat, $this->direktur]] as [$orang, $atasan]) {
        AlatUjiPenempatan::tulis($orang, '2027-01-01', $this->unitSatu, ['manager_id' => $atasan]);
    }
    $this->alamat = fn (Employee $orang): string => "/admin/karyawan/{$orang->id}";
    $this->hr = fn (): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'ViewAll:Employee', 'View:Employee');
    // Akun milik Manajer, tanpa izin melihat semua orang.
    $this->atasan = function (string ...$izin): PeramburUji {
        $browser = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', ...$izin);
        $this->manajer->forceFill(['user_id' => User::query()->max('id')])->save();

        return $browser;
    };
    $this->akses = fn (): array => DB::table('access_logs')->where('subject_type', Employee::class)->orderBy('id')->get()
        ->map(fn (stdClass $baris): array => [$baris->action, $baris->subject_id])->all();
});

it('menampilkan penempatan hari ini, dan riwayatnya dari tanggal terbaru', function () {
    AlatUjiPenempatan::tulis($this->staf, '2027-02-01', $this->unitDua, ['manager_id' => $this->kerabat, 'reason_id' => AlatUjiPenempatan::alasan(AssignmentReasonCode::Promotion)]);
    AlatUjiPenempatan::tulis($this->staf, '2027-02-15', $this->unitSatu, ['manager_id' => $this->direktur, 'voided_at' => now()]);
    EmployeeAssignment::factory()->exited()->create(['employee_id' => $this->staf, 'effective_from' => '2027-06-01']);

    // Judulnya tanpa nama orang, karena judul tersimpan di riwayat browser.
    ($this->hr)()->buka(($this->alamat)($this->staf))->assertOk()->assertSee('<title>', false)->assertDontSeeText(['Lihat Staf', '15 Feb 2027', 'Direktur Fiktif', 'From', 'Legal entity'])->assertSeeTextInOrder([
        'Nama', 'Staf Fiktif', 'Nomor induk', 'F-Staf', 'Status', 'Aktif', 'Jabatan', 'Jabatan Dua', 'Departemen', 'Departemen Dua',
        'Atasan', 'Kerabat Fiktif', 'Cabang', 'Cabang Dua', 'Badan hukum', 'Badan Dua',
        'Riwayat penempatan', 'Mulai', 'Sampai', 'Status', 'Jabatan', 'Departemen', 'Cabang', 'Badan hukum', 'Atasan', 'Alasan',
        'Mulai', '1 Jun 2027', '-', 'Keluar', '-', '-',
        '1 Feb 2027', '31 Mei 2027', 'Aktif', 'Jabatan Dua', 'Departemen Dua', 'Cabang Dua', 'Badan Dua', 'Kerabat Fiktif', 'Promosi',
        '1 Jan 2027', '31 Jan 2027', 'Aktif', 'Jabatan Satu', 'Departemen Satu', 'Cabang Satu', 'Badan Satu', 'Manajer Fiktif', 'Penempatan awal',
    ]);
    expect(array_column(app(PlacementHistory::class)->of($this->staf), 'is_current'))->toBe([false, true, false]);
});

it('membuka karyawan yang penempatannya belum mulai atau belum ada', function () {
    $baru = Employee::factory()->create(['name' => 'Calon Fiktif']);
    $browser = ($this->hr)();
    $browser->buka(($this->alamat)($baru))->assertOk()->assertSeeTextInOrder(['Calon Fiktif', 'Belum berlaku', 'Riwayat penempatan', 'Belum ada penempatan.']);

    AlatUjiPenempatan::tulis($baru, '2027-03-11', $this->unitDua, ['status' => 'onboarding']);
    $browser->buka(($this->alamat)($baru))->assertOk()->assertSeeTextInOrder(['Calon Fiktif', 'Belum berlaku', 'Riwayat penempatan', '11 Mar 2027', 'Onboarding', 'Jabatan Dua']);
});

it('hanya membuka karyawan di jenjang bawah bila tanpa izin melihat semua orang', function () {
    $bawahanStaf = Employee::factory()->create(['name' => 'Magang Fiktif']);
    AlatUjiPenempatan::tulis($bawahanStaf, '2027-01-01', $this->unitSatu, ['manager_id' => $this->staf]);
    $browser = ($this->atasan)('View:Employee');
    $status = fn (): array => array_map(fn (Employee $orang): int => $browser->buka(($this->alamat)($orang))->status(),
        [$this->staf, $bawahanStaf, $this->manajer, $this->direktur, $this->kerabat]);

    expect($status())->toBe([200, 200, 403, 403, 403])
        // Yang ditolak tidak tercatat sebagai pembacaan.
        ->and(($this->akses)())->toBe([['lihat', $this->staf->id], ['lihat', $bawahanStaf->id]]);
    $browser->buka(($this->alamat)($this->staf))->assertSeeText('Manajer Fiktif')->assertDontSeeText(['Alasan', 'Penempatan awal']);

    // Halaman yang masih terbuka ikut tertutup begitu orangnya pindah.
    AlatUjiPenempatan::tulis($this->staf, '2027-03-10', $this->unitSatu, ['manager_id' => $this->kerabat]);
    $browser->panggil(ViewEmployee::class, '$refresh')->assertForbidden();
    expect($status())->toBe([403, 403, 403, 403, 403]);
});

it('mewajibkan izinnya, dan hanya menawarkan tombol Lihat kepada pemegangnya', function () {
    $tautan = url(($this->alamat)($this->staf));
    $tanpa = ($this->atasan)();
    $tanpa->buka('/admin/karyawan')->assertOk()->assertSeeText('Staf Fiktif')->assertDontSee($tautan, false);
    $tanpa->buka(($this->alamat)($this->staf))->assertForbidden();

    ($this->atasan)('View:Employee')->buka('/admin/karyawan')->assertOk()->assertSee($tautan, false)->assertSeeText('Lihat');
    AlatUjiOrganisasi::masukDenganIzin($this, 'View:Employee', 'ViewAll:Employee')->buka(($this->alamat)($this->staf))->assertForbidden();
    // Yang tercatat hanya kedua pembukaan daftarnya.
    expect(($this->akses)())->toBe([['lihat', null], ['lihat', null]]);
});

it('tidak mengirim nomor identitas dan kewarganegaraan ke browser', function (string $siapa) {
    $browser = $siapa === 'hr' ? ($this->hr)() : ($this->atasan)('View:Employee');
    $isi = $browser->buka(($this->alamat)($this->staf))->assertOk()->getContent().$browser->panggil(ViewEmployee::class, '$refresh')->assertOk()->getContent();
    $tersimpan = (array) DB::table('employees')->where('id', $this->staf->id)->sole();
    $nomor = array_filter(array_map(fn (string $kolom) => $this->staf->fresh()->{$kolom}, $this->staf->getHidden()));
    // Yang terenkripsi dan blind index-nya juga tidak boleh ikut.
    $rahasia = [...array_values($nomor), ...array_values(array_filter(array_intersect_key($tersimpan, array_flip($this->staf->getHidden()))))];

    expect(count($rahasia))->toBeGreaterThan(10)
        ->and(array_values(array_filter($rahasia, fn (string $satu): bool => str_contains($isi, $satu))))->toBe([])
        ->and($isi)->not->toContain('nationality')->not->toContain('ewarganegaraan');
})->with(['hr', 'atasan']);

it('menyisipkan bagian dari modul lain menurut urutannya, tanpa mengubah modul ini', function () {
    $terima = [];
    Event::listen(EmployeePageBuilding::class, function (EmployeePageBuilding $halaman) use (&$terima): void {
        $terima[] = [$halaman->employee->id, $halaman->viewer->id];
        $halaman->add(Section::make('Bagian Kedua')->schema([TextEntry::make('kedua')->state('Isi Kedua')]), 20);
    });
    Event::listen(EmployeePageBuilding::class, fn (EmployeePageBuilding $halaman) => $halaman->add(Section::make('Bagian Pertama'), 10));
    $browser = ($this->atasan)('View:Employee');

    $browser->buka(($this->alamat)($this->kerabat))->assertForbidden();
    expect($terima)->toBe([]);
    $browser->buka(($this->alamat)($this->staf))->assertOk()->assertSeeTextInOrder(['Riwayat penempatan', 'Bagian Pertama', 'Bagian Kedua', 'Isi Kedua']);
    expect(array_unique($terima, SORT_REGULAR))->toBe([[$this->staf->id, $this->manajer->fresh()->user_id]]);
});

it('tidak tampil bila pembukaannya gagal dicatat', function () {
    $browser = ($this->hr)();
    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('Galat karangan'));

    $browser->buka(($this->alamat)($this->staf))->assertServerError()->assertDontSee('Staf Fiktif');
});
