<?php

// Semua pengguna, peran, karyawan, dan nomor di sini karangan.

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Organization\Filament\Resources\Employees\Pages\ListEmployees;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Services\EmployeeDirectory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

    $this->orang = fn (string $nama, string $nomor, array $isi = []): Employee => Employee::factory()->create(['name' => $nama, 'employee_number' => $nomor, ...$isi]);
    $this->semua = fn (): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'ViewAll:Employee');
    // Direktur membawahi Manajer, lalu Staf. Kerabat bekerja di luar jenjang Manajer.
    $this->jenjang = function (): void {
        $this->direktur = ($this->orang)('Direktur Fiktif', 'F-01');
        $this->manajer = ($this->orang)('Manajer Fiktif', 'F-02');
        $this->penyelia = ($this->orang)('Penyelia Fiktif', 'F-03');
        $this->staf = ($this->orang)('Staf Fiktif', 'F-04');
        $this->kerabat = ($this->orang)('Kerabat Fiktif', 'F-05');

        foreach ([[$this->direktur, null], [$this->manajer, $this->direktur], [$this->penyelia, $this->manajer], [$this->staf, $this->penyelia], [$this->kerabat, $this->direktur]] as [$orang, $atasan]) {
            AlatUjiPenempatan::tulis($orang, '2027-01-01', $this->unitSatu, ['manager_id' => $atasan]);
        }
    };
    // Masuk dengan izin itu, sebagai akun milik karyawan ini.
    $this->masukSebagai = function (Employee $orang, string ...$izin): PeramburUji {
        $browser = AlatUjiOrganisasi::masukDenganIzin($this, ...$izin);
        $orang->forceFill(['user_id' => User::query()->max('id')])->save();

        return $browser;
    };
});

/** @return list<string> Nama yang tampil di tabel, dari atas ke bawah. */
function namaDiDaftar(PeramburUji $browser, array $isian = [], string $method = '$refresh', array $parameter = []): array
{
    $html = $browser->panggil(ListEmployees::class, $method, $isian, $parameter)->assertOk()->json('components.0.effects.html');
    preg_match_all('/[A-Z][a-z]+ Fiktif/', strip_tags((string) $html), $temuan);

    return $temuan[0];
}

it('menampilkan penempatan hari ini, termasuk yang keluar dan yang belum mulai', function () {
    $pindah = ($this->orang)('Andi Fiktif', 'F-10');
    AlatUjiPenempatan::tulis($pindah, '2027-01-01', $this->unitSatu);
    AlatUjiPenempatan::tulis($pindah, '2027-02-01', $this->unitDua, ['voided_at' => now()]);
    AlatUjiPenempatan::tulis($pindah, '2027-03-11', $this->unitDua, ['status' => 'onboarding']);
    $keluar = ($this->orang)('Budi Fiktif', 'F-11');
    AlatUjiPenempatan::tulis($keluar, '2027-01-01', $this->unitSatu);
    DB::table('employee_assignments')->insert(['employee_id' => $keluar->id, 'effective_from' => '2027-03-01', 'status' => 'exited', 'recorder_id' => 1, 'created_at' => now()]);
    AlatUjiPenempatan::tulis(($this->orang)('Cici Fiktif', 'F-12'), '2027-04-01', $this->unitSatu);

    $this->travelTo('2027-03-10 14:59:59');
    $browser = ($this->semua)();
    $browser->buka('/admin/karyawan')->assertOk()->assertDontSeeText('di bawah Anda')->assertSeeTextInOrder([
        'Nama', 'Nomor induk', 'Jabatan', 'Departemen', 'Cabang', 'Badan hukum', 'Status',
        'Andi Fiktif', 'F-10', 'Jabatan Satu', 'Departemen Satu', 'Cabang Satu', 'Badan Satu', 'Aktif',
        'Budi Fiktif', 'F-11', '-', '-', '-', '-', 'Keluar', 'Cici Fiktif', 'F-12', '-', '-', '-', '-', 'Belum berlaku',
    ]);

    // Pukul 00.00 WIT tanggal 11.
    $this->travelTo('2027-03-10 15:00:00');
    $browser->buka('/admin/karyawan')->assertSeeTextInOrder(['Andi Fiktif', 'Jabatan Dua', 'Departemen Dua', 'Cabang Dua', 'Badan Dua', 'Onboarding', 'Budi Fiktif']);
});

it('mencari, menyaring, dan mengurutkan', function () {
    AlatUjiPenempatan::tulis(($this->orang)('Andi Fiktif', 'F-12'), '2027-01-01', $this->unitDua);
    AlatUjiPenempatan::tulis(($this->orang)('Budi Fiktif', 'F-11'), '2027-01-01', $this->unitSatu);
    AlatUjiPenempatan::tulis(($this->orang)('Cici Fiktif', 'F-10'), '2027-01-01', $this->unitSatu, ['status' => 'onboarding']);
    $browser = ($this->semua)();
    $hasil = function (array $isian, string $method = '$refresh', array $parameter = []) use ($browser): array {
        $browser->buka('/admin/karyawan')->assertOk();

        return namaDiDaftar($browser, $isian, $method, $parameter);
    };
    $saring = fn (string $nama, mixed $isi): array => $hasil(["tableDeferredFilters.{$nama}" => $isi], 'applyTableFilters');

    expect($hasil(['tableSearch' => 'bUDI']))->toBe(['Budi Fiktif'])
        ->and($hasil(['tableSearch' => 'f-10']))->toBe(['Cici Fiktif'])
        ->and($hasil([], 'sortTable', ['employee_number', 'asc']))->toBe(['Cici Fiktif', 'Budi Fiktif', 'Andi Fiktif'])
        ->and($hasil([], 'sortTable', ['branch_name', 'asc']))->toBe(['Andi Fiktif', 'Budi Fiktif', 'Cici Fiktif'])
        ->and($saring('status.values', ['onboarding']))->toBe(['Cici Fiktif'])
        ->and($saring('legal_entity_id.value', (string) $this->unitDua['legalEntity']->id))->toBe(['Andi Fiktif'])
        ->and($saring('branch_id.value', (string) $this->unitSatu['branch']->id))->toBe(['Budi Fiktif', 'Cici Fiktif'])
        ->and($saring('department_id.value', (string) $this->unitDua['department']->id))->toBe(['Andi Fiktif']);
});

it('hanya menampilkan bawahan di semua jenjang bila tanpa izin melihat semua orang', function () {
    ($this->jenjang)();
    $browser = ($this->masukSebagai)($this->manajer, 'ViewAny:Employee');

    $browser->buka('/admin/karyawan')->assertOk()->assertSeeText('Karyawan di semua jenjang di bawah Anda.')
        ->assertSeeTextInOrder(['Penyelia Fiktif', 'Staf Fiktif'])->assertDontSeeText(['Direktur Fiktif', 'Kerabat Fiktif', 'F-02']);
    // Juga saat pencarian dan saringannya dikirim sendiri.
    expect(namaDiDaftar($browser, ['tableSearch' => 'fiktif']))->toBe(['Penyelia Fiktif', 'Staf Fiktif'])
        ->and(namaDiDaftar($browser, ['tableSearch' => 'direktur']))->toBe([]);

    // Pindah ke atasan lain langsung menutup aksesnya.
    AlatUjiPenempatan::tulis($this->penyelia, '2027-03-10', $this->unitSatu, ['manager_id' => $this->kerabat]);
    $browser->buka('/admin/karyawan')->assertOk()->assertDontSeeText(['Penyelia Fiktif', 'Staf Fiktif'])
        ->assertSeeText(['Tidak ada karyawan yang bisa ditampilkan', 'minta HR memeriksa atasan mereka']);
});

it('tidak menampilkan siapa pun untuk akun yang tidak terhubung ke karyawan', function () {
    ($this->jenjang)();
    $akun = User::factory()->create();

    expect(app(EmployeeDirectory::class)->listFor($akun)->pluck('name')->all())->toBe([]);
});

it('tidak membaca nomor identitas untuk daftar', function () {
    ($this->jenjang)();
    $browser = ($this->semua)();
    $nomor = Employee::query()->get()->flatMap(fn (Employee $orang): array => array_filter(array_map(fn (string $kolom) => $orang->{$kolom}, $orang->getHidden())));
    $terbaca = [];
    Employee::retrieved(function (Employee $orang) use (&$terbaca): void {
        $terbaca = [...$terbaca, ...array_keys($orang->getAttributes())];
    });
    $isi = $browser->buka('/admin/karyawan')->assertOk()->getContent().$browser->panggil(ListEmployees::class, '$refresh')->assertOk()->getContent();

    expect($nomor)->toHaveCount(30)->and($nomor->filter(fn (string $satu): bool => str_contains($isi, $satu))->all())->toBe([])
        ->and(array_values(array_unique($terbaca)))->toBe(['id', 'employee_number', 'name', 'status', 'legal_entity_id', 'branch_id', 'department_id',
            'position_id', 'legal_entity_name', 'branch_name', 'department_name', 'position_name']);
});

it('mewajibkan izinnya, dan menolak system admin', function () {
    AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAll:Employee')->buka('/admin/karyawan')->assertForbidden();
    $admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);
    $browser = new PeramburUji($this)->masuk($admin);

    $browser->buka('/admin')->assertOk()->assertDontSee('/admin/karyawan');
    $browser->buka('/admin/karyawan')->assertForbidden();
    expect(DB::table('access_logs')->where('subject_type', Employee::class)->exists())->toBeFalse();
});

it('dicatat sekali saat dibuka, dan tidak tampil bila pencatatannya gagal', function () {
    ($this->jenjang)();
    $browser = ($this->semua)();
    preg_match_all('/wire:effects="([^"]+)"/', (string) $browser->buka('/admin/karyawan')->assertOk()->getContent(), $temuan);
    $diAlamat = array_keys(array_merge(...array_map(fn (string $teks): array => json_decode(html_entity_decode($teks, ENT_QUOTES), true)['url'] ?? [], $temuan[1])));
    $browser->panggil(ListEmployees::class, '$refresh', ['tableSearch' => 'staf'])->assertOk();

    // Nama yang dicari tidak boleh masuk alamat halaman.
    expect($diAlamat)->toContain('tableSort')->not->toContain('tableSearch')
        ->and(DB::table('access_logs')->get(['action', 'subject_type', 'subject_id'])->map(fn (stdClass $baris): array => (array) $baris)->all())
        ->toBe([['action' => 'lihat', 'subject_type' => Employee::class, 'subject_id' => null]]);

    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('Galat karangan'));
    $browser->buka('/admin/karyawan')->assertServerError()->assertDontSee('Staf Fiktif');
});
