<?php

// Semua pengguna, peran, badan hukum, dan departemen di sini karangan.

use App\Modules\Organization\Actions\ChangeLegalEntityMarks;
use App\Modules\Organization\Filament\Resources\Departments\Pages\CreateDepartment;
use App\Modules\Organization\Filament\Resources\Departments\Pages\EditDepartment;
use App\Modules\Organization\Filament\Resources\Departments\Pages\ListDepartments;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    [$this->satu, $this->dua, $this->tiga] = array_map(fn (string $nama) => LegalEntity::factory()->create(['name' => $nama]), ['Badan Satu', 'Badan Dua', 'Badan Tiga']);
    $this->departemen = Department::factory()->create(['name' => 'Uji Satu']);
    $this->tandai = fn (LegalEntity ...$badan) => array_map(fn (LegalEntity $b) => LegalEntityDepartment::factory()->for($b)->for($this->departemen)->create(), $badan);
    $this->alamatUbah = "/admin/departemen/{$this->departemen->id}/ubah";
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:Department", $izin));
    $this->pemakai = fn (?Department $departemen = null): array => ($departemen ?? $this->departemen)->fresh()->legalEntities->pluck('name')->all();
});

it('menambah departemen beserta badan hukumnya, lalu menggantinya, dan mencatat semuanya', function () {
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/departemen/tambah')->assertOk()->assertSeeTextInOrder(['Badan Dua', 'Badan Satu', 'Badan Tiga'])->assertDontSeeText('Buat & buat lainnya');
    $browser->panggil(CreateDepartment::class, 'create', ['data.name' => ' Uji  Dua ', 'data.legal_entity_ids' => [(string) $this->satu->id, (string) $this->dua->id]])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/departemen'));
    $baru = Department::query()->where('name', 'Uji Dua')->sole();
    expect(($this->pemakai)($baru))->toBe(['Badan Dua', 'Badan Satu']);

    // Penanda milik departemen lain di badan hukum yang sama tidak boleh ikut dilepas.
    $milikLain = LegalEntityDepartment::factory()->for($this->dua)->create();

    $browser->buka("/admin/departemen/{$baru->id}/ubah")->assertOk();
    $browser->panggil(EditDepartment::class, 'save', ['data.name' => 'Uji Baru', 'data.legal_entity_ids' => [(string) $this->satu->id, (string) $this->tiga->id]])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/departemen'));

    $browser->buka('/admin/departemen')->assertOk()->assertSeeTextInOrder(['Nama', 'Dipakai di', 'Status',
        'Uji Baru', 'Badan Satu', 'Badan Tiga', 'Aktif', 'Ubah', 'Uji Satu', 'Belum dipakai', 'Aktif', 'Ubah']);
    $lepas = LegalEntityDepartment::query()->where(['legal_entity_id' => $this->dua->id, 'department_id' => $baru->id])->sole();
    expect($milikLain->fresh()->is_active)->toBeTrue()->and(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['name' => 'Uji Dua', 'is_active' => true]], ['updated', ['name' => 'Uji Dua'], ['name' => 'Uji Baru']],
    ])->and(AlatUjiOrganisasi::riwayat($lepas))->toEqual([
        ['created', [], ['legal_entity_id' => $this->dua->id, 'department_id' => $baru->id, 'is_active' => true]],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menampilkan alasan isian ditolak di isiannya, dan tidak menyimpan sebagian', function (array $isian, string $kolom, string $pesan) {
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/departemen/tambah');
    $browser->panggil(CreateDepartment::class, 'create', ['data.name' => 'Uji Dua', ...$isian])->assertOk();

    expect($browser->galat(CreateDepartment::class))->toBe([$kolom => [$pesan]])->and(Department::query()->count())->toBe(1);
})->with([
    'nama kosong' => [['data.name' => ''], 'data.name', 'Nama wajib diisi.'],
    'nama kembar' => [['data.name' => ' uji  SATU '], 'data.name', 'Nama departemen ini sudah dipakai.'],
    'badan hukum karangan' => [['data.legal_entity_ids' => ['0']], 'data.legal_entity_ids.0', 'Dipakai di badan hukum yang dipilih tidak terdaftar.'],
]);

it('tidak menyimpan namanya bila badan hukumnya ditolak', function () {
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/departemen/tambah');
    // Orang lain menonaktifkan badan hukumnya tepat sesudah pilihannya diperiksa.
    Department::created(fn () => $this->satu->forceFill(['is_active' => false])->save());
    $browser->panggil(CreateDepartment::class, 'create', ['data.name' => 'Uji Dua', 'data.legal_entity_ids' => [(string) $this->satu->id]])->assertOk();
    expect($browser->galat(CreateDepartment::class))->toBe(['data.legal_entity_ids' => ['Badan hukum ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.']])
        ->and(Department::query()->count())->toBe(1);

    $this->departemen->forceFill(['is_active' => false])->save();
    $browser->buka($this->alamatUbah);
    $browser->panggil(EditDepartment::class, 'save', ['data.name' => 'Uji Baru', 'data.legal_entity_ids' => [(string) $this->dua->id]])->assertOk();

    expect($browser->galat(EditDepartment::class))->toBe(['data.legal_entity_ids' => ['Departemen ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.']])
        ->and($this->departemen->fresh()->name)->toBe('Uji Satu')->and(($this->pemakai)())->toBe([]);
});

it('hanya menawarkan badan hukum aktif, kecuali yang sudah tercentang, supaya bisa dilepas', function () {
    ($this->tandai)($this->dua);
    LegalEntity::query()->whereKey([$this->dua->id, $this->tiga->id])->update(['is_active' => false]);
    $browser = ($this->masuk)('ViewAny', 'Update');

    $browser->buka($this->alamatUbah)->assertSeeTextInOrder(['Badan Dua', 'Badan Satu'])->assertDontSeeText('Badan Tiga');
    $browser->panggil(EditDepartment::class, 'save', ['data.legal_entity_ids' => []])->assertJsonPath('components.0.effects.redirect', url('/admin/departemen'));
    expect(($this->pemakai)())->toBe([]);
    $browser->buka($this->alamatUbah)->assertDontSeeText('Badan Dua');
});

it('tidak menimpa perubahan orang lain sesudah halamannya dibuka', function () {
    [$penanda] = ($this->tandai)($this->satu);
    $browser = ($this->masuk)('ViewAny', 'Update');
    $browser->buka($this->alamatUbah);
    // Orang lain mengganti namanya, melepas Badan Satu, dan menambah Badan Dua.
    $this->departemen->forceFill(['name' => 'Uji Lain'])->save();
    $penanda->forceFill(['is_active' => false])->save();
    ($this->tandai)($this->dua);
    $browser->panggil(EditDepartment::class, 'save', ['data.legal_entity_ids' => [(string) $this->satu->id, (string) $this->tiga->id]])->assertOk();

    expect($this->departemen->fresh()->name)->toBe('Uji Lain')->and(($this->pemakai)())->toBe(['Badan Dua', 'Badan Tiga']);
    // Isi semula hanya boleh datang dari server.
    $browser->panggil(EditDepartment::class, 'save', ['opened.name' => 'Karangan'])->assertServerError();
});

it('menampilkan pesan, bukan galat, bila departemennya masih dipakai', function () {
    $dipakai = Department::query()->findOrFail(EmployeeAssignment::factory()->create()->department_id);
    $browser = ($this->masuk)('ViewAny', 'Delete');
    $browser->buka('/admin/departemen');

    expect(AlatUjiOrganisasi::tekan($browser, ListDepartments::class, 'delete', $dipakai))
        ->toBe(['Tidak ada yang berubah', 'Departemen ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.'])
        ->and($dipakai->fresh())->not->toBeNull();
});

it('mengunci departemennya selama badan hukumnya diganti, supaya orang lain menunggu', function () {
    // Keluar dari transaksi tes, supaya koneksi lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::commit();
    ($this->tandai)($this->satu);
    $kunci = DB::transaction(function (): ?string {
        app(ChangeLegalEntityMarks::class)->handle($this->departemen, [$this->satu->id], []);

        return AlatUjiOrganisasi::galatKoneksiLain('select from departments for no key update nowait');
    });

    expect($kunci)->toBe('55P03');
});
