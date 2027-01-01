<?php

// Semua pengguna, peran, golongan, dan jabatan di sini karangan.

use App\Modules\Organization\Filament\Resources\JobGrades\Pages\CreateJobGrade;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\EditJobGrade;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\ListJobGrades;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\PositionGrade;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->golongan = JobGrade::factory()->create(['name' => 'Uji Satu', 'rank' => 10]);
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:JobGrade", $izin));
});

it('menambah dan mengubah golongan lewat Action, dan mengurutkan daftarnya dari yang tertinggi', function () {
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/golongan/tambah')->assertOk()->assertSeeText('Angka yang lebih besar berarti golongan lebih tinggi.')->assertDontSeeText('Buat & buat lainnya');
    $browser->panggil(CreateJobGrade::class, 'create', ['data.name' => ' Uji  Dua ', 'data.rank' => '5'])->assertJsonPath('components.0.effects.redirect', url('/admin/golongan'));
    $baru = JobGrade::query()->where('name', 'Uji Dua')->sole();
    $browser->buka('/admin/golongan')->assertOk()->assertSeeTextInOrder(['Urutan', 'Nama', 'Status', '10', 'Uji Satu', 'Aktif', 'Ubah', '5', 'Uji Dua', 'Aktif', 'Ubah']);

    $browser->buka("/admin/golongan/{$baru->id}/ubah")->assertOk();
    $browser->panggil(EditJobGrade::class, 'save', ['data.name' => 'Uji Baru', 'data.rank' => '20'])->assertJsonPath('components.0.effects.redirect', url('/admin/golongan'));
    $browser->buka('/admin/golongan')->assertSeeTextInOrder(['20', 'Uji Baru', '10', 'Uji Satu']);
    expect(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['name' => 'Uji Dua', 'rank' => 5, 'is_active' => true]],
        ['updated', ['name' => 'Uji Dua', 'rank' => 5], ['name' => 'Uji Baru', 'rank' => 20]],
    ]);
});

it('menampilkan alasan isian ditolak di isiannya', function (array $isian, string $kolom, string $pesan) {
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/golongan/tambah');
    $browser->panggil(CreateJobGrade::class, 'create', ['data.name' => 'Uji Dua', 'data.rank' => '5', ...$isian])->assertOk();

    expect($browser->galat(CreateJobGrade::class))->toBe([$kolom => [$pesan]])->and(JobGrade::query()->count())->toBe(1);
})->with([
    'nama kosong' => [['data.name' => ''], 'data.name', 'Nama wajib diisi.'],
    'nama kembar' => [['data.name' => ' uji  SATU '], 'data.name', 'Nama golongan ini sudah dipakai.'],
    'urutan kosong' => [['data.rank' => ''], 'data.rank', 'Urutan wajib diisi.'],
    'urutan kembar' => [['data.rank' => '10'], 'data.rank', 'Urutan ini sudah dipakai golongan lain.'],
    'urutan pecahan' => [['data.rank' => '1.5'], 'data.rank', 'Urutan harus berupa bilangan bulat.'],
    'urutan terlalu besar' => [['data.rank' => '99999999999999999999'], 'data.rank', 'Urutan harus berupa bilangan bulat.'],
]);

it('tidak menimpa isian yang diganti orang lain sesudah halamannya dibuka', function () {
    $browser = ($this->masuk)('ViewAny', 'Update');
    $browser->buka("/admin/golongan/{$this->golongan->id}/ubah");
    $this->golongan->forceFill(['rank' => 30])->save();
    $browser->panggil(EditJobGrade::class, 'save', ['data.name' => 'Uji Baru'])->assertOk();

    $golongan = $this->golongan->fresh();
    expect([$golongan->name, $golongan->rank])->toBe(['Uji Baru', 30]);
    // Isi semula hanya boleh datang dari server.
    $browser->panggil(EditJobGrade::class, 'save', ['opened.name' => 'Karangan'])->assertServerError();
});

it('menampilkan pesan, bukan galat, bila golongannya masih dipakai', function () {
    $dipakai = PositionGrade::factory()->create()->jobGrade;
    $browser = ($this->masuk)('ViewAny', 'Delete');
    $browser->buka('/admin/golongan');

    expect(AlatUjiOrganisasi::tekan($browser, ListJobGrades::class, 'delete', $dipakai))
        ->toBe(['Tidak ada yang berubah', 'Golongan ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.'])
        ->and($dipakai->fresh())->not->toBeNull();
});
