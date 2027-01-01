<?php

// Semua pengguna, peran, badan hukum, dan cabang di sini karangan.

use App\Models\User;
use App\Modules\Organization\Contracts\BranchTimeZone;
use App\Modules\Organization\Filament\Resources\Branches\Pages\CreateBranch;
use App\Modules\Organization\Filament\Resources\Branches\Pages\EditBranch;
use App\Modules\Organization\Filament\Resources\Branches\Pages\ListBranches;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->badan = LegalEntity::factory()->create(['name' => 'Badan Satu']);
    $this->cabang = Branch::factory()->for($this->badan)->create(['name' => 'Uji Satu']);
    $this->alamatUbah = "/admin/cabang/{$this->cabang->id}/ubah";
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:Branch", $izin));
});

it('menambah dan mengubah cabang lewat Action, dan menampilkan zona waktunya sebagai WIB, WITA, atau WIT', function () {
    $lain = LegalEntity::factory()->create(['name' => 'Badan Dua']);
    Branch::factory()->for($lain)->create(['name' => 'Uji Tiga', 'time_zone' => BranchTimeZone::Jayapura]);
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/cabang/tambah')->assertOk()->assertSeeTextInOrder(['WIB', 'WITA', 'WIT'])->assertDontSeeText(['Asia/', 'Buat & buat lainnya']);
    $browser->panggil(CreateBranch::class, 'create', ['data.legal_entity_id' => $this->badan->id, 'data.name' => ' Uji  Dua ', 'data.time_zone' => 'Asia/Jakarta'])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/cabang'));
    $baru = Branch::query()->where('name', 'Uji Dua')->sole();

    $browser->buka("/admin/cabang/{$baru->id}/ubah")->assertOk();
    $browser->panggil(EditBranch::class, 'save', ['data.legal_entity_id' => $lain->id, 'data.time_zone' => 'Asia/Makassar', 'data.is_active' => false])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/cabang'));

    $browser->buka('/admin/cabang')->assertOk()->assertDontSeeText('Asia/')->assertSeeTextInOrder(['Nama', 'Badan hukum', 'Zona waktu', 'Status',
        'Uji Dua', 'Badan Dua', 'WITA', 'Aktif', 'Ubah', 'Uji Satu', 'Badan Satu', 'WIB', 'Aktif', 'Ubah', 'Uji Tiga', 'Badan Dua', 'WIT', 'Aktif', 'Ubah']);
    expect(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['legal_entity_id' => $this->badan->id, 'name' => 'Uji Dua', 'time_zone' => 'Asia/Jakarta', 'is_active' => true]],
        ['updated', ['legal_entity_id' => $this->badan->id, 'time_zone' => 'Asia/Jakarta'], ['legal_entity_id' => $lain->id, 'time_zone' => 'Asia/Makassar']],
    ]);
});

it('mewajibkan izin sendiri di setiap halaman, juga lewat alamat langsung', function (array $izin, array $status) {
    $browser = ($this->masuk)(...$izin);
    $hasil = array_map(fn (string $alamat): int => $browser->buka($alamat)->status(), ['/admin/cabang', '/admin/cabang/tambah', $this->alamatUbah]);

    expect($hasil)->toBe($status);
})->with([
    'tanpa izin' => [[], [403, 403, 403]],
    'tanpa ViewAny' => [['View', 'Create', 'Update', 'Delete'], [403, 403, 403]],
    'daftar' => [['ViewAny', 'View', 'Delete'], [200, 403, 403]],
    'tambah' => [['ViewAny', 'Create'], [200, 200, 403]],
    'ubah' => [['ViewAny', 'Update'], [200, 403, 200]],
]);

it('menolak system admin di setiap halaman', function () {
    $admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:sinkron-izin');
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);
    $browser = new PeramburUji($this)->masuk($admin);

    $browser->buka('/admin')->assertOk()->assertDontSeeText('Cabang');
    foreach (['/admin/cabang', '/admin/cabang/tambah', $this->alamatUbah] as $alamat) {
        $browser->buka($alamat)->assertForbidden();
    }
});

it('menonaktifkan, mengaktifkan, dan menghapus dari daftar', function () {
    $browser = ($this->masuk)('ViewAny', 'Update', 'Delete');
    $browser->buka('/admin/cabang');
    $tekan = fn (string $tombol): array => AlatUjiOrganisasi::tekan($browser, ListBranches::class, $tombol, $this->cabang);

    expect($tekan('deactivate'))->toBe(['Dinonaktifkan'])->and($this->cabang->fresh()->is_active)->toBeFalse();
    $browser->buka('/admin/cabang');
    expect($tekan('activate'))->toBe(['Diaktifkan'])->and($this->cabang->fresh()->is_active)->toBeTrue();
    $browser->buka('/admin/cabang');
    expect($tekan('delete'))->toBe(['Data berhasil dihapus'])->and($this->cabang->fresh())->toBeNull();
});

it('tidak menjalankan tombol tanpa izinnya, juga bila dikirim paksa', function (string $izinLain, string $tombol, string $label) {
    $browser = ($this->masuk)('ViewAny', 'View', 'Create', $izinLain);
    $browser->buka('/admin/cabang')->assertDontSeeText($label);

    expect(AlatUjiOrganisasi::tekan($browser, ListBranches::class, $tombol, $this->cabang))->toBe([])
        ->and($this->cabang->fresh()?->is_active)->toBeTrue();
})->with([['Delete', 'deactivate', 'Nonaktifkan'], ['Update', 'delete', 'Hapus']]);

it('menampilkan pesan, bukan galat, bila cabangnya masih dipakai atau badan hukumnya nonaktif', function () {
    $dipakai = Branch::query()->findOrFail(EmployeeAssignment::factory()->create()->branch_id);
    $nonaktif = Branch::factory()->for(LegalEntity::factory()->state(['is_active' => false]))->create(['is_active' => false]);
    $browser = ($this->masuk)('ViewAny', 'Update', 'Delete');
    $browser->buka('/admin/cabang');

    expect(AlatUjiOrganisasi::tekan($browser, ListBranches::class, 'delete', $dipakai))
        ->toBe(['Tidak ada yang berubah', 'Cabang ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.']);
    $browser->buka('/admin/cabang');
    expect(AlatUjiOrganisasi::tekan($browser, ListBranches::class, 'activate', $nonaktif))
        ->toBe(['Tidak ada yang berubah', 'Badan hukum ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.'])
        ->and([$dipakai->fresh()->is_active, $nonaktif->fresh()->is_active])->toBe([true, false]);

    // Memindahkan cabang yang sudah dipakai ditolak di isian badan hukumnya.
    $browser->buka("/admin/cabang/{$dipakai->id}/ubah");
    $browser->panggil(EditBranch::class, 'save', ['data.legal_entity_id' => $this->badan->id])->assertOk();
    expect($browser->galat(EditBranch::class))->toBe(['data.legal_entity_id' => [
        'Cabang ini sudah dipakai di penempatan karyawan, jadi tidak bisa dipindah ke badan hukum lain. Buat cabang baru di sana.',
    ]])->and($dipakai->fresh()->legal_entity_id)->toBe($dipakai->legal_entity_id);
});

it('menampilkan alasan isian ditolak di isiannya', function (array $isian, string $kolom, string $pesan) {
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/cabang/tambah');
    $browser->panggil(CreateBranch::class, 'create', ['data.legal_entity_id' => $this->badan->id, 'data.name' => 'Uji Dua', 'data.time_zone' => 'Asia/Jakarta', ...$isian])->assertOk();

    expect($browser->galat(CreateBranch::class))->toBe([$kolom => [$pesan]])->and(Branch::query()->count())->toBe(1);
})->with([
    'nama kosong' => [['data.name' => ''], 'data.name', 'Nama wajib diisi.'],
    'nama kembar' => [['data.name' => ' uji  SATU '], 'data.name', 'Nama cabang ini sudah dipakai di badan hukum yang sama.'],
    'tanpa badan hukum' => [['data.legal_entity_id' => null], 'data.legal_entity_id', 'Badan hukum wajib diisi.'],
    'zona waktu lain' => [['data.time_zone' => 'Asia/Tokyo'], 'data.time_zone', 'Zona waktu yang dipilih tidak terdaftar.'],
]);

it('hanya menawarkan badan hukum aktif, kecuali yang sudah menjadi pemilik cabangnya', function () {
    $nonaktif = LegalEntity::factory()->create(['name' => 'Badan Nonaktif', 'is_active' => false]);
    $cabang = Branch::factory()->for($nonaktif)->create();
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');

    $browser->buka('/admin/cabang/tambah')->assertSeeText('Badan Satu')->assertDontSeeText('Badan Nonaktif');
    $browser->panggil(CreateBranch::class, 'create', ['data.legal_entity_id' => $nonaktif->id, 'data.name' => 'Uji Dua', 'data.time_zone' => 'Asia/Jakarta']);
    expect($browser->galat(CreateBranch::class))->toBe(['data.legal_entity_id' => ['Badan hukum yang dipilih tidak terdaftar.']]);

    $browser->buka("/admin/cabang/{$cabang->id}/ubah")->assertSeeText('Badan Nonaktif');
    $browser->panggil(EditBranch::class, 'save', ['data.name' => 'Uji Baru'])->assertJsonPath('components.0.effects.redirect', url('/admin/cabang'));
    expect($cabang->fresh()->name)->toBe('Uji Baru');
});

it('tidak menimpa isian yang diganti orang lain sesudah halamannya dibuka', function () {
    $browser = ($this->masuk)('ViewAny', 'Update');
    $browser->buka($this->alamatUbah);
    $lain = LegalEntity::factory()->create();
    $this->cabang->forceFill(['legal_entity_id' => $lain->id, 'time_zone' => BranchTimeZone::Jayapura])->save();
    $browser->panggil(EditBranch::class, 'save', ['data.name' => 'Uji Baru'])->assertOk();

    $cabang = $this->cabang->fresh();
    expect([$cabang->legal_entity_id, $cabang->name, $cabang->time_zone])->toBe([$lain->id, 'Uji Baru', BranchTimeZone::Jayapura]);
    // Isi semula hanya boleh datang dari server.
    $browser->panggil(EditBranch::class, 'save', ['opened.name' => 'Karangan'])->assertServerError();
});
