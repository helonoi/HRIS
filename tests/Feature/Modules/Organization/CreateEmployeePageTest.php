<?php

// Semua pengguna, peran, karyawan, dan nomor di sini karangan.

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;
use Tests\Feature\PeramburUji;

const NIK_UJI_FORM = '9971064506900031';
const WNA_UJI_FORM = ['data.nationality' => 'JP', 'data.nik' => null, 'data.passport_number' => 'fiktif-p31', 'data.residence_permit_number' => 'FIKTIFIZIN0031', 'data.residence_permit_expires_on' => '2028-01-31'];

beforeEach(function () {
    $this->travelTo('2027-03-10 12:00:00');
    [$this->unit, $this->lain] = [AlatUjiPenempatan::unit(), AlatUjiPenempatan::unit()];
    foreach (['legalEntity' => 'Badan', 'branch' => 'Cabang', 'department' => 'Departemen', 'position' => 'Jabatan'] as $kunci => $jenis) {
        $this->unit[$kunci]->forceFill(['name' => "{$jenis} Satu"])->save();
        $this->lain[$kunci]->forceFill(['name' => "{$jenis} Dua"])->save();
    }
    $this->atasan = Employee::factory()->create(['name' => 'Atasan Fiktif', 'employee_number' => 'F-Atasan']);
    AlatUjiPenempatan::tulis($this->atasan, '2027-01-01', $this->unit);

    $this->identitas = ['data.name' => ' Karyawan  Fiktif ', 'data.employee_number' => 'F-31', 'data.nik' => '997106 450690.0031'];
    $this->badan = ['data.effective_from' => '2027-04-01', 'data.legal_entity_id' => (string) $this->unit['legalEntity']->id];
    $this->pekerjaan = ['data.branch_id' => (string) $this->unit['branch']->id, 'data.department_id' => (string) $this->unit['department']->id,
        'data.position_id' => (string) $this->unit['position']->id, 'data.manager_id' => (string) $this->atasan->id];

    $this->buka = function (string ...$izin): PeramburUji {
        $browser = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'Create:Employee', ...($izin ?: ['ViewAll:Employee', 'View:Employee']));
        $browser->buka('/admin/karyawan/tambah')->assertOk();

        return $browser;
    };
    $this->isi = fn (PeramburUji $browser, array $isian): TestResponse => $browser->panggil(CreateEmployee::class, '$refresh', $isian)->assertOk();
    // Mengisi satu langkah, lalu menekan Selanjutnya. Benar bila form-nya pindah langkah.
    $this->lanjut = function (PeramburUji $browser, int $langkah, array $isian = []): bool {
        $this->respons = $browser->panggil(CreateEmployee::class, 'callSchemaComponentMethod', $isian, ['form.data::wizard', 'nextStep', ['currentStepIndex' => $langkah]])->assertOk();

        return in_array('next-wizard-step', array_column($this->respons->json('components.0.effects.dispatches') ?? [], 'name'), true);
    };
    // Sampai ringkasan. Badan hukumnya dikirim lebih dulu, seperti di browser, karena menggantinya mengosongkan unit di bawahnya.
    $this->sampaiRingkasan = function (PeramburUji $browser, array $identitas = [], array $pekerjaan = []): PeramburUji {
        expect(($this->lanjut)($browser, 0, [...$this->identitas, ...$identitas]))->toBeTrue();
        ($this->isi)($browser, $this->badan);
        expect(($this->lanjut)($browser, 1, [...$this->pekerjaan, ...$pekerjaan]))->toBeTrue();

        return $browser;
    };
    $this->simpan = fn (PeramburUji $browser, array $isian = []): TestResponse => $browser->panggil(CreateEmployee::class, 'create', $isian);
    $this->galat = fn (PeramburUji $browser): array => $browser->galat(CreateEmployee::class);
    $this->isiTabel = fn (): string => (string) json_encode(array_map(fn (string $tabel) => DB::table($tabel)->orderBy('id')->get(), ['employees', 'employee_assignments', 'audits']));
    $this->teks = fn (): string => (string) preg_replace('/\s+/', ' ', strip_tags((string) $this->respons->json('components.0.effects.html')));
});

it('menyimpan karyawan beserta penempatan onboarding-nya sesudah ringkasan', function () {
    $browser = ($this->buka)();
    $semula = ($this->isiTabel)();
    ($this->sampaiRingkasan)($browser, ['data.bpjs_health_number' => '9999988880031']);

    // Memeriksa tiap langkah tidak menyimpan apa pun.
    expect(($this->isiTabel)())->toBe($semula)
        ->and(str_contains(($this->teks)(), 'Identitas Nama Karyawan Fiktif Nomor induk F-31 Kewarganegaraan Indonesia NIK ••••••••0031 NPWP Belum diisi '
            .'Nomor BPJS Kesehatan ••••••••0031 Nomor BPJS Ketenagakerjaan Belum diisi Pekerjaan Status Onboarding Tanggal mulai 1 Apr 2027 Badan hukum Badan Satu '
            .'Cabang Cabang Satu Departemen Departemen Satu Jabatan Jabatan Satu Atasan Atasan Fiktif (F-Atasan), Jabatan Satu'))->toBeTrue(($this->teks)())
        ->and($this->respons->json('components.0.effects.html'))->not->toContain(NIK_UJI_FORM)->not->toContain('997106 450690.0031')->not->toContain('9999988880031');

    $baru = fn (): Employee => Employee::query()->where('employee_number', 'F-31')->sole();
    ($this->simpan)($browser)->assertJsonPath('components.0.effects.redirect', url("/admin/karyawan/{$baru()->id}"));
    $baris = EmployeeAssignment::query()->where('employee_id', $baru()->id)->sole();

    expect([$baru()->name, $baru()->nationality, $baru()->nik, $baru()->bpjs_health_number, $baru()->npwp_number, $baru()->passport_number, $baru()->user_id])
        ->toBe(['Karyawan Fiktif', 'ID', NIK_UJI_FORM, '9999988880031', null, null, null])
        ->and([$baris->effective_from->format('Y-m-d'), $baris->status, $baris->reason_id, $baris->manager_id, $baris->recorder_id])
        ->toBe(['2027-04-01', AssignmentStatus::Onboarding, AlatUjiPenempatan::alasan(AssignmentReasonCode::InitialPlacement)->id, $this->atasan->id, User::query()->max('id')])
        ->and([$baris->legal_entity_id, $baris->branch_id, $baris->department_id, $baris->position_id])->toBe(array_column($this->unit, 'id'))
        ->and(($this->isiTabel)())->not->toContain(NIK_UJI_FORM);
});

it('menyimpan WNA tanpa NIK, dan karyawan tanpa atasan', function () {
    $browser = ($this->buka)('ViewAll:Employee');
    ($this->sampaiRingkasan)($browser, WNA_UJI_FORM, ['data.manager_id' => null, 'data.without_manager' => true]);
    // Nomor paspor yang pendek hanya memperlihatkan sepertiganya.
    expect(str_contains(($this->teks)(), 'Kewarganegaraan Jepang NIK Belum diisi'))->toBeTrue()
        ->and(str_contains(($this->teks)(), 'Nomor paspor ••••••••P31 Nomor izin tinggal ••••••••0031 Izin tinggal berlaku sampai 31 Jan 2028'))->toBeTrue(($this->teks)())
        ->and(str_contains(($this->teks)(), 'Atasan Tanpa atasan'))->toBeTrue();

    // Tanpa izin melihat rincian, kembali ke daftarnya.
    ($this->simpan)($browser)->assertJsonPath('components.0.effects.redirect', url('/admin/karyawan'));
    $baru = Employee::query()->where('employee_number', 'F-31')->sole();
    expect([$baru->nationality, $baru->nik, $baru->passport_number, $baru->residence_permit_number, $baru->residence_permit_expires_on])->toBe(['JP', null, 'FIKTIFP31', 'FIKTIFIZIN0031', '2028-01-31'])
        ->and(EmployeeAssignment::query()->where('employee_id', $baru->id)->sole()->manager_id)->toBeNull();
});

it('menahan langkah identitas yang salah, dengan pesan di isiannya', function (array $isian, array $galat) {
    $lama = Employee::factory()->create(['name' => 'Pemilik Rahasia', 'employee_number' => 'F-Lama', 'nik' => '9971064506900032', 'passport_number' => 'FIKTIFP32']);
    $keluar = Employee::factory()->create(['name' => 'Pemilik Rahasia', 'nik' => '9971064506900033']);
    AlatUjiPenempatan::tulis($lama, '2027-01-01', $this->unit);
    AlatUjiPenempatan::tulis($keluar, '2026-01-01', $this->unit);
    EmployeeAssignment::factory()->exited()->create(['employee_id' => $keluar, 'effective_from' => '2026-06-01']);
    $browser = ($this->buka)();
    $semula = ($this->isiTabel)();

    expect(($this->lanjut)($browser, 0, [...$this->identitas, ...$isian]))->toBeFalse()
        ->and(($this->galat)($browser))->toBe(array_map(fn (string $pesan): array => [$pesan], $galat))
        ->and(($this->isiTabel)())->toBe($semula)
        ->and($this->respons->getContent())->not->toContain('Pemilik Rahasia');
})->with([
    // Yang salah format tampil semuanya sekaligus.
    'kosong dan salah format' => [['data.name' => ' ', 'data.nik' => '997106450690003', 'data.bpjs_health_number' => '99999', 'data.employee_number' => str_repeat('F', 151)], [
        'data.name' => 'Nama wajib diisi.', 'data.employee_number' => 'Nomor induk paling panjang 150 karakter.',
        'data.nik' => 'NIK ditolak: harus tepat 16 angka.', 'data.bpjs_health_number' => 'Nomor BPJS Kesehatan ditolak: harus tepat 13 angka.']],
    'WNI tanpa NIK' => [['data.nik' => null], ['data.nik' => 'NIK wajib diisi.']],
    'WNA tanpa dokumen' => [['data.nationality' => 'JP'], ['data.passport_number' => 'Nomor paspor wajib diisi.', 'data.residence_permit_number' => 'Nomor izin tinggal wajib diisi.',
        'data.residence_permit_expires_on' => 'Izin tinggal berlaku sampai wajib diisi.']],
    'bukan negara' => [['data.nationality' => 'EU'], ['data.nationality' => 'Kewarganegaraan yang dipilih tidak terdaftar.', 'data.passport_number' => 'Nomor paspor wajib diisi.',
        'data.residence_permit_number' => 'Nomor izin tinggal wajib diisi.', 'data.residence_permit_expires_on' => 'Izin tinggal berlaku sampai wajib diisi.']],
    'NIK dipakai' => [['data.nik' => '99710645-06900032'], ['data.nik' => 'NIK ini sudah dipakai.']],
    'NIK milik yang sudah keluar' => [['data.nik' => '9971064506900033'],
        ['data.nik' => 'NIK ini milik orang yang sudah tercatat keluar atau batal bergabung. Catat lewat proses masuk lagi, bukan sebagai karyawan baru.']],
    'NPWP sama dengan NIK' => [['data.npwp_number' => NIK_UJI_FORM], ['data.npwp_number' => 'NPWP ini sama dengan NIK karyawan ini. Kosongkan NPWP-nya.']],
    'paspor dipakai' => [[...WNA_UJI_FORM, 'data.passport_number' => 'fiktifp32'], ['data.passport_number' => 'Nomor paspor ini sudah dipakai.']],
    'nomor induk dipakai' => [['data.employee_number' => 'f-lama'], ['data.employee_number' => 'Nomor induk ini sudah dipakai.']],
    'nomor induk berupa NIK' => [['data.employee_number' => NIK_UJI_FORM], ['data.employee_number' => 'Nomor induk ini tampak seperti NIK. Isi NIK di kolomnya sendiri.']],
]);

it('menahan langkah pekerjaan yang salah, dengan pesan di isiannya', function (Closure $isian, array $galat) {
    $browser = ($this->buka)();
    $isian = $isian->call($this);
    $semula = ($this->isiTabel)();
    ($this->lanjut)($browser, 0, $this->identitas);
    ($this->isi)($browser, $this->badan);

    expect(($this->lanjut)($browser, 1, [...$this->pekerjaan, ...$isian]))->toBeFalse()
        ->and(($this->galat)($browser))->toBe(array_map(fn (string $pesan): array => [$pesan], $galat))
        ->and(($this->isiTabel)())->toBe($semula);
})->with([
    'kosong' => [fn () => ['data.effective_from' => null, 'data.branch_id' => null, 'data.department_id' => null, 'data.position_id' => null, 'data.manager_id' => null], [
        'data.effective_from' => 'Tanggal mulai wajib diisi.', 'data.branch_id' => 'Cabang wajib diisi.', 'data.department_id' => 'Departemen wajib diisi.', 'data.position_id' => 'Jabatan wajib diisi.',
        'data.manager_id' => 'Atasan wajib diisi.']],
    'tanpa atasan' => [fn () => ['data.manager_id' => null], ['data.manager_id' => 'Atasan wajib diisi.']],
    'unit badan hukum lain' => [fn () => ['data.branch_id' => $this->lain['branch']->id, 'data.department_id' => $this->lain['department']->id, 'data.position_id' => $this->lain['position']->id], [
        'data.branch_id' => 'Cabang yang dipilih tidak terdaftar.', 'data.department_id' => 'Departemen yang dipilih tidak terdaftar.', 'data.position_id' => 'Jabatan yang dipilih tidak terdaftar.']],
    'penanda nonaktif' => [function () {
        LegalEntityDepartment::query()->where('department_id', $this->unit['department']->id)->sole()->forceFill(['is_active' => false])->save();

        return [];
    }, ['data.department_id' => 'Departemen yang dipilih tidak terdaftar.']],
    'jabatan belum bergolongan' => [fn () => ['data.position_id' => AlatUjiPenempatan::jabatan($this->unit['legalEntity'], sejak: '2027-04-02')->id],
        ['data.effective_from' => 'Jabatan ini belum punya golongan pada tanggal ini. Pilih tanggal lain, atau lengkapi golongan jabatannya.']],
]);

it('tidak menghapus isian saat kembali ke langkah sebelumnya', function () {
    $browser = ($this->sampaiRingkasan)(($this->buka)(), WNA_UJI_FORM);
    // Kembali tidak mengirim apa pun ke server. Kewarganegaraannya diperbaiki, lalu form-nya dimajukan lagi.
    expect(($this->lanjut)($browser, 0, ['data.nationality' => 'ID', 'data.nik' => NIK_UJI_FORM]))->toBeTrue()
        ->and(($this->lanjut)($browser, 1))->toBeTrue()
        ->and(($this->teks)())->toContain('Cabang Satu')->not->toContain('Nomor paspor');
    ($this->simpan)($browser);

    // Paspor yang sudah terlanjur diisi tidak ikut tersimpan.
    $baru = Employee::query()->where('employee_number', 'F-31')->sole();
    expect([$baru->nationality, $baru->nik, $baru->passport_number, $baru->residence_permit_number, $baru->residence_permit_expires_on])->toBe(['ID', NIK_UJI_FORM, null, null, null])
        ->and(AlatUjiPenempatan::riwayat($baru))->toBe(['2027-04-01 onboarding']);
});

it('mengosongkan unit bila badan hukumnya diganti, dan atasan bila ia tidak bekerja pada tanggal barunya', function () {
    $browser = ($this->sampaiRingkasan)(($this->buka)());
    $data = fn (): array => array_intersect_key(json_decode($browser->snapshot[CreateEmployee::class], true)['data']['data'][0], array_flip(['branch_id', 'department_id', 'position_id', 'manager_id']));

    ($this->isi)($browser, ['data.effective_from' => '2027-01-01']);
    expect(array_filter($data()))->toHaveCount(4);
    ($this->isi)($browser, ['data.effective_from' => '2026-12-31']);
    expect($data()['manager_id'])->toBeNull()->and(array_filter($data()))->toHaveCount(3);
    ($this->isi)($browser, ['data.legal_entity_id' => (string) $this->lain['legalEntity']->id]);
    expect(array_filter($data()))->toBe([]);
});

it('tidak meninggalkan data setengah jadi bila penyimpanannya gagal', function () {
    $browser = ($this->sampaiRingkasan)(($this->buka)());
    config(['app.debug' => false]);
    EmployeeAssignment::created(fn () => throw new RuntimeException('Galat karangan'));
    $semula = ($this->isiTabel)();

    ($this->simpan)($browser)->assertServerError();
    expect(($this->isiTabel)())->toBe($semula);
});

it('menolak NIK yang dipakai orang lain selama form-nya diisi', function () {
    $browser = ($this->sampaiRingkasan)(($this->buka)());
    Employee::factory()->create(['name' => 'Pemilik Rahasia', 'nik' => NIK_UJI_FORM]);
    $semula = ($this->isiTabel)();

    $respons = ($this->simpan)($browser)->assertOk();
    expect(($this->galat)($browser))->toBe(['data.nik' => ['NIK ini sudah dipakai.']])
        ->and($respons->getContent())->not->toContain('Pemilik Rahasia')
        // Form-nya kembali ke langkah yang salah.
        ->and(array_column($respons->json('components.0.effects.dispatches'), 'name'))->toContain('form-validation-error')
        ->and(($this->isiTabel)())->toBe($semula);
});

it('hanya menawarkan atasan yang bekerja pada tanggal mulai dan boleh dilihat penggunanya', function () {
    foreach (['Staf' => ['2027-01-01', $this->atasan], 'Kerabat_' => ['2027-01-01', null], 'Calon' => ['2027-04-02', null]] as $nama => [$mulai, $atasan]) {
        $this->{$nama} = Employee::factory()->create(['name' => "{$nama} Fiktif", 'employee_number' => "F-{$nama}"]);
        AlatUjiPenempatan::tulis($this->{$nama}, $mulai, $this->unit, ['manager_id' => $atasan]);
    }
    EmployeeAssignment::factory()->exited()->create(['employee_id' => AlatUjiPenempatan::tulis(Employee::factory()->create(['name' => 'Mantan Fiktif']), '2027-01-01', $this->unit)->employee_id, 'effective_from' => '2027-04-01']);
    $cari = function (PeramburUji $browser, string $teks): array {
        $hasil = $browser->panggil(CreateEmployee::class, 'callSchemaComponentMethod', [], ['form.manager_id', 'getSearchResultsForJs', ['search' => $teks]])->assertOk();

        return array_column($hasil->json('components.0.effects.returns.0'), 'label');
    };

    $hr = ($this->buka)();
    expect($cari($hr, 'fiktif'))->toBe([]);
    ($this->isi)($hr, $this->badan);
    expect($cari($hr, 'FIKTIF'))->toBe(['Atasan Fiktif (F-Atasan), Jabatan Satu', 'Kerabat_ Fiktif (F-Kerabat_), Jabatan Satu', 'Staf Fiktif (F-Staf), Jabatan Satu'])
        ->and($cari($hr, 'f-staf'))->toHaveCount(1)->and($cari($hr, '_'))->toBe(['Kerabat_ Fiktif (F-Kerabat_), Jabatan Satu'])->and($cari($hr, '%'))->toBe([]);

    // Tanpa izin melihat semua orang, hanya bawahannya. Nama orang lain juga tidak keluar lewat id yang diubah di browser.
    $terbatas = ($this->buka)('View:Employee');
    $this->atasan->forceFill(['user_id' => User::query()->max('id')])->save();
    ($this->isi)($terbatas, $this->badan);
    expect($cari($terbatas, 'fiktif'))->toBe(['Staf Fiktif (F-Staf), Jabatan Satu']);
    ($this->lanjut)($terbatas, 0, $this->identitas);
    expect(($this->lanjut)($terbatas, 1, [...$this->pekerjaan, 'data.manager_id' => (string) $this->{'Kerabat_'}->id]))->toBeFalse()
        ->and(array_keys(($this->galat)($terbatas)))->toBe(['data.manager_id'])
        ->and($this->respons->getContent())->not->toContain('Kerabat_ Fiktif');
});

it('mewajibkan izin menambah, juga selama form-nya terbuka, dan mencatat pembukaannya', function () {
    $akses = fn (): array => DB::table('access_logs')->where('subject_type', Employee::class)->get()->map(fn (stdClass $baris): array => [$baris->action, $baris->subject_id])->all();
    $tanpa = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'ViewAll:Employee', 'View:Employee');
    $tanpa->buka('/admin/karyawan/tambah')->assertForbidden();
    AlatUjiOrganisasi::masukDenganIzin($this, 'Create:Employee')->buka('/admin/karyawan/tambah')->assertForbidden();
    expect($akses())->toBe([]);
    $tanpa->buka('/admin/karyawan')->assertOk()->assertDontSeeText('Tambah karyawan');

    $browser = ($this->buka)();
    expect($akses())->toBe([['lihat', null], ['lihat', null]]);
    ($this->sampaiRingkasan)($browser);
    Permission::findByName('Create:Employee')->roles()->get()->each->revokePermissionTo('Create:Employee');
    ($this->simpan)($browser)->assertForbidden();
    expect(Employee::query()->where('employee_number', 'F-31')->exists())->toBeFalse();
});

it('tidak terbuka bila pembukaannya gagal dicatat', function () {
    $browser = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'ViewAll:Employee', 'Create:Employee');
    $browser->buka('/admin/karyawan')->assertSeeText('Tambah karyawan')->assertSee(url('/admin/karyawan/tambah'), false);
    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('Galat karangan'));

    $browser->buka('/admin/karyawan/tambah')->assertServerError();
});
