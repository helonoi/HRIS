<?php

// Semua pengguna, peran, dan badan hukum di sini karangan.

use App\Models\User;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\CreateLegalEntity;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\EditLegalEntity;
use App\Modules\Organization\Filament\Resources\LegalEntities\Pages\ListLegalEntities;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\LegalEntity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->badan = LegalEntity::factory()->create(['name' => 'Uji Satu']);
    $this->alamatUbah = "/admin/badan-hukum/{$this->badan->id}/ubah";
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:LegalEntity", $izin));
});

it('menambah dan mengubah badan hukum lewat Action, atas nama pengguna yang login', function () {
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/badan-hukum/tambah')->assertOk()->assertDontSeeText('Buat & buat lainnya');
    $browser->panggil(CreateLegalEntity::class, 'create', ['data.name' => "  Uji \t Dua "])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/badan-hukum'));
    $baru = LegalEntity::query()->where('name', 'Uji Dua')->sole();

    $browser->buka("/admin/badan-hukum/{$baru->id}/ubah")->assertOk();
    $browser->panggil(EditLegalEntity::class, 'save', ['data.name' => 'Uji Tiga', 'data.is_active' => false])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/badan-hukum'));

    $browser->buka('/admin/badan-hukum')->assertOk()->assertSeeTextInOrder(['Nama', 'Status', 'Uji Satu', 'Aktif', 'Ubah', 'Uji Tiga', 'Aktif', 'Ubah']);
    expect(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['name' => 'Uji Dua', 'is_active' => true]],
        ['updated', ['name' => 'Uji Dua'], ['name' => 'Uji Tiga']],
    ])->and(DB::table('audits')->where('auditable_id', $baru->id)->where('auditable_type', LegalEntity::class)->pluck('user_id')->unique()->all())
        ->toBe([User::query()->sole()->id]);
});

it('mewajibkan izin sendiri di setiap halaman, juga lewat alamat langsung', function (array $izin, array $status) {
    $browser = ($this->masuk)(...$izin);
    $hasil = array_map(fn (string $alamat): int => $browser->buka($alamat)->status(), ['/admin/badan-hukum', '/admin/badan-hukum/tambah', $this->alamatUbah]);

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

    $browser->buka('/admin')->assertOk()->assertDontSeeText('Badan Hukum');
    foreach (['/admin/badan-hukum', '/admin/badan-hukum/tambah', $this->alamatUbah] as $alamat) {
        $browser->buka($alamat)->assertForbidden();
    }
});

it('menonaktifkan, mengaktifkan, dan menghapus dari daftar', function () {
    $browser = ($this->masuk)('ViewAny', 'Update', 'Delete');
    $tekan = fn (string $tombol): array => AlatUjiOrganisasi::tekan($browser, ListLegalEntities::class, $tombol, $this->badan);

    $browser->buka('/admin/badan-hukum')->assertSeeText('Nonaktifkan')->assertDontSeeText('Aktifkan');
    expect($tekan('deactivate'))->toBe(['Dinonaktifkan'])->and($this->badan->fresh()->is_active)->toBeFalse();

    $browser->buka('/admin/badan-hukum')->assertSeeText('Aktifkan')->assertDontSeeText('Nonaktifkan');
    expect($tekan('activate'))->toBe(['Diaktifkan'])->and($this->badan->fresh()->is_active)->toBeTrue();

    $browser->buka('/admin/badan-hukum');
    expect($tekan('delete'))->toBe(['Data berhasil dihapus'])->and($this->badan->fresh())->toBeNull();
});

it('menampilkan pesan, bukan galat, bila badan hukumnya masih dipakai', function (string $tombol, string $pesan) {
    Branch::factory()->for($this->badan)->create();
    $browser = ($this->masuk)('ViewAny', 'Update', 'Delete');
    $browser->buka('/admin/badan-hukum');

    expect(AlatUjiOrganisasi::tekan($browser, ListLegalEntities::class, $tombol, $this->badan))->toBe(['Tidak ada yang berubah', $pesan])
        ->and($this->badan->fresh()?->is_active)->toBeTrue();
})->with([
    ['deactivate', 'Badan hukum ini masih punya cabang aktif. Nonaktifkan cabangnya lebih dulu.'],
    ['delete', 'Badan hukum ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.'],
]);

it('tidak menjalankan tombol tanpa izinnya, juga bila dikirim paksa', function (string $izinLain, string $tombol, string $label, bool $aktif) {
    $this->badan->forceFill(['is_active' => $aktif])->save();
    $browser = ($this->masuk)('ViewAny', 'View', 'Create', $izinLain);
    $browser->buka('/admin/badan-hukum')->assertDontSeeText($label);

    expect(AlatUjiOrganisasi::tekan($browser, ListLegalEntities::class, $tombol, $this->badan))->toBe([])
        ->and($this->badan->fresh()?->is_active)->toBe($aktif);
})->with([
    ['Delete', 'deactivate', 'Nonaktifkan', true],
    ['Delete', 'activate', 'Aktifkan', false],
    ['Update', 'delete', 'Hapus', true],
]);

it('tidak mengaktifkan lagi yang sudah dinonaktifkan orang lain', function () {
    $browser = ($this->masuk)('ViewAny', 'Update');
    $browser->buka('/admin/badan-hukum');
    $this->badan->forceFill(['is_active' => false])->save();

    expect(AlatUjiOrganisasi::tekan($browser, ListLegalEntities::class, 'deactivate', $this->badan))->toBe([])
        ->and($this->badan->fresh()->is_active)->toBeFalse();
});

it('menampilkan alasan nama ditolak di isiannya', function (string $nama, string $pesan) {
    $lain = LegalEntity::factory()->create();
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');

    foreach ([CreateLegalEntity::class => ['/admin/badan-hukum/tambah', 'create'], EditLegalEntity::class => ["/admin/badan-hukum/{$lain->id}/ubah", 'save']] as $halaman => [$alamat, $method]) {
        $browser->buka($alamat);
        $browser->panggil($halaman, $method, ['data.name' => $nama])->assertOk();
        expect($browser->galat($halaman))->toBe(['data.name' => [$pesan]]);
    }

    expect(LegalEntity::query()->orderBy('id')->pluck('name')->all())->toBe(['Uji Satu', $lain->name]);
})->with([
    'kosong' => ['', 'Nama wajib diisi.'],
    'tidak terlihat' => ["\u{200B}", 'Nama tidak boleh kosong.'],
    'terlalu panjang' => [str_repeat('a', 151), 'Nama paling panjang 150 karakter.'],
    'kembar' => [' uji  SATU ', 'Nama badan hukum ini sudah dipakai.'],
]);
