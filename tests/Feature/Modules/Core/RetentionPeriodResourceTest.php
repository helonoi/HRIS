<?php

// Semua pengguna, peran, jenis data, dan masa simpan di sini karangan.

use App\Models\User;
use App\Modules\Core\Filament\Resources\RetentionPeriods\Pages\CreateRetentionPeriod;
use App\Modules\Core\Models\RetentionPeriod;
use App\Modules\Core\Modules\ModuleFinder;
use App\Modules\Core\Services\RetentionDates;
use App\Modules\Core\Services\RetentionPeriods;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

const ALAMAT_MASA_SIMPAN = '/admin/masa-simpan';

beforeEach(function () {
    // Di WIB sudah 1 Juli, di UTC masih 30 Juni.
    $this->travelTo('2027-06-30 17:00:00');
    // Panelnya tetap berisi halaman sungguhan. Hanya jenis datanya yang fiktif.
    $this->pakaiModul = fn (string $folder) => $this->app->instance(ModuleFinder::class, new ModuleFinder(base_path($folder), 'Tests\Fixtures\ModulFiktif'));
    ($this->pakaiModul)('tests/Fixtures/ModulFiktif');
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:RetentionPeriod", $izin));
    $this->catat = fn (int $bulan, string $berlaku, array $lain = []): RetentionPeriod => RetentionPeriod::factory()
        ->create(['data_type' => 'uji.catatan', 'months' => $bulan, 'effective_from' => $berlaku, ...$lain]);
});

/** Isian yang diterima, kecuali yang diganti. */
function isianMasaSimpan(array $ganti = []): array
{
    $isian = [...['data_type' => 'uji.catatan', 'months' => '3', 'effective_from' => '2027-07-08', 'policy_reference' => 'Dokumen Fiktif 1'], ...$ganti];

    return array_combine(array_map(fn (string $nama): string => "data.{$nama}", array_keys($isian)), $isian);
}

it('menampilkan semua catatan dengan statusnya, yang terbaru lebih dulu di tiap jenis data', function () {
    $pencatat = User::factory()->create(['name' => 'Budi Fiktif']);
    ($this->catat)(11, '2027-01-01', ['policy_reference' => 'Dokumen Lama', 'recorder_id' => $pencatat->id]);
    ($this->catat)(12, '2027-07-01');
    ($this->catat)(13, '2027-07-01');
    ($this->catat)(14, '2027-07-02');
    ($this->catat)(15, '2027-07-03');
    ($this->catat)(16, '2027-07-03');
    ($this->catat)(21, '2027-01-01', ['data_type' => 'uji.arsip']);

    ($this->masuk)('ViewAny')->buka(ALAMAT_MASA_SIMPAN)->assertOk()->assertSeeTextInOrder([
        'Jenis data', 'Lama simpan', 'Berlaku mulai', 'Status', 'Rujukan dokumen kebijakan', 'Dicatat oleh', 'Dicatat pada',
        'Arsip fiktif id', 'uji.arsip', '21 bulan', 'Berlaku',
        'Catatan fiktif', 'uji.catatan', '16 bulan', '3 Juli 2027', 'Belum berlaku', '15 bulan', '3 Juli 2027', 'Diganti',
        '14 bulan', '2 Juli 2027', 'Belum berlaku', '13 bulan', '1 Juli 2027', 'Berlaku', '12 bulan', '1 Juli 2027', 'Diganti',
        '11 bulan', '1 Januari 2027', 'Diganti', 'Dokumen Lama', 'Budi Fiktif', "ID {$pencatat->id}", '1 Jul 2027 00:00 WIB',
    ])->assertDontSeeText(['Belum diatur', 'Ubah', 'Hapus']);

    // Besoknya di WIB, yang 14 bulan berlaku dan yang 13 bulan diganti.
    $this->travelTo('2027-07-01 17:00:00');
    ($this->masuk)('ViewAny')->buka(ALAMAT_MASA_SIMPAN)->assertOk()
        ->assertSeeTextInOrder(['16 bulan', 'Belum berlaku', '15 bulan', 'Diganti', '14 bulan', 'Berlaku', '13 bulan', 'Diganti']);
    expect(app(RetentionPeriods::class)->monthsOn('uji.catatan', RetentionDates::today()))->toBe(14);
});

it('menyebut jenis data yang belum pernah diatur sampai semuanya diisi', function () {
    $browser = ($this->masuk)('ViewAny');
    $browser->buka(ALAMAT_MASA_SIMPAN)->assertOk()->assertSeeText('Belum diatur: Catatan fiktif, Arsip fiktif id. Datanya tidak dihapus sampai masa simpannya diisi.')
        ->assertSeeText('Tidak ada data yang dihapus sebelum masa simpannya diisi.');

    // Yang belum berlaku sudah tampil di daftarnya.
    ($this->catat)(3, '2027-07-08');
    $browser->buka(ALAMAT_MASA_SIMPAN)->assertOk()->assertSeeText('Belum diatur: Arsip fiktif id. Datanya');
});

it('tetap menampilkan catatan yang jenis data atau akun pencatatnya sudah tidak ada', function () {
    $pencatat = User::factory()->create(['name' => 'Budi Fiktif']);
    ($this->catat)(3, '2027-01-01', ['data_type' => 'uji.lama', 'recorder_id' => $pencatat->id]);
    $pencatat->deleteQuietly();

    ($this->masuk)('ViewAny')->buka(ALAMAT_MASA_SIMPAN)->assertOk()
        ->assertSeeTextInOrder(['Tidak terdaftar lagi', 'uji.lama', '3 bulan', 'Berlaku', 'Akun sudah dihapus', "ID {$pencatat->id}"]);
});

it('mencatat isian formulir atas nama pengguna yang login', function () {
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka(ALAMAT_MASA_SIMPAN)->assertOk()->assertSee(url(ALAMAT_MASA_SIMPAN.'/tambah'), false);
    $browser->buka(ALAMAT_MASA_SIMPAN.'/tambah')->assertOk()->assertSeeText('tanpa nama orang')->assertDontSeeText(['Buat & buat lainnya', 'Masa simpan dihitung']);
    expect(json_decode($browser->snapshot[CreateRetentionPeriod::class], true)['data']['data'][0]['effective_from'])->toBe('2027-07-08');

    $browser->panggil(CreateRetentionPeriod::class, 'create', isianMasaSimpan(['policy_reference' => " \u{A0}Dokumen Fiktif 1 "]))
        ->assertJsonPath('components.0.effects.redirect', url(ALAMAT_MASA_SIMPAN));
    $baru = RetentionPeriod::query()->sole();

    expect($baru->only(['data_type', 'months', 'policy_reference']))->toBe(['data_type' => 'uji.catatan', 'months' => 3, 'policy_reference' => 'Dokumen Fiktif 1'])
        ->and($baru->effective_from->format('Y-m-d'))->toBe('2027-07-08')
        ->and($baru->recorder->can('Create:RetentionPeriod'))->toBeTrue();
});

it('menjelaskan jenis data yang dipilih', function (?int $berlaku, string $penjelasan) {
    $berlaku === null ?: ($this->catat)($berlaku, '2027-07-01');
    ($this->catat)(9, '2027-07-02');
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka(ALAMAT_MASA_SIMPAN.'/tambah');

    expect($browser->panggil(CreateRetentionPeriod::class, '$refresh', ['data.data_type' => 'uji.catatan'])->assertOk()->json('components.0.effects.html'))->toContain($penjelasan);
})->with([
    [null, 'Masa simpan dihitung sejak catatan dibuat. Belum ada yang berlaku hari ini, jadi datanya tidak dihapus.'],
    [24, 'Masa simpan dihitung sejak catatan dibuat. Yang berlaku hari ini 24 bulan.'],
]);

it('menolak isian yang salah di isiannya, tanpa mencatat apa pun', function (array $ganti, string $pesan) {
    ($this->catat)(24, '2027-01-01');
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka(ALAMAT_MASA_SIMPAN.'/tambah');
    $browser->panggil(CreateRetentionPeriod::class, 'create', isianMasaSimpan($ganti))->assertOk();

    expect($browser->galat(CreateRetentionPeriod::class))->toBe(['data.'.array_key_first($ganti) => [$pesan]])->and(RetentionPeriod::query()->count())->toBe(1);
})->with([
    'jenis data kosong' => [['data_type' => null], 'Jenis data wajib diisi.'],
    'jenis data tidak terdaftar' => [['data_type' => 'uji.lain'], 'Jenis data yang dipilih tidak terdaftar.'],
    'lama kosong' => [['months' => ''], 'Lama simpan wajib diisi.'],
    'lama nol' => [['months' => '0'], 'Lama simpan harus berupa bilangan bulat dari 1 sampai 1.200 bulan.'],
    'lama pecahan' => [['months' => '1.5'], 'Lama simpan harus berupa bilangan bulat dari 1 sampai 1.200 bulan.'],
    'lama terlalu panjang' => [['months' => '1201'], 'Lama simpan harus berupa bilangan bulat dari 1 sampai 1.200 bulan.'],
    'tanggal kosong' => [['effective_from' => null], 'Berlaku mulai wajib diisi.'],
    'kemarin di WIB, hari ini di UTC' => [['effective_from' => '2027-06-30', 'months' => '25'], 'Tanggal berlaku tidak boleh sebelum hari ini.'],
    'pemendekan sebelum jeda' => [['effective_from' => '2027-07-07'], 'Masa simpan yang baru diisi atau dipendekkan paling cepat berlaku 8 Juli 2027.'],
    'rujukan berisi spasi tak terlihat' => [['policy_reference' => " \u{A0}\u{200B}"], 'Rujukan dokumen kebijakan wajib diisi.'],
]);

it('menolak pengguna tanpa izinnya', function (array $izin, bool $bolehMelihat) {
    ($this->catat)(3, '2027-01-01');
    $browser = ($this->masuk)(...$izin);
    $daftar = $browser->buka(ALAMAT_MASA_SIMPAN);

    $bolehMelihat ? $daftar->assertOk()->assertDontSee('/tambah', false) : $daftar->assertForbidden();
    $browser->buka(ALAMAT_MASA_SIMPAN.'/tambah')->assertForbidden();
})->with(['tanpa izin' => [[], false], 'hanya melihat' => [['ViewAny'], true]]);

it('hanya membuat dua izin, dan tidak memberikannya ke system admin', function () {
    $admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:sinkron-izin');
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);
    $browser = new PeramburUji($this)->masuk($admin);

    $browser->buka(ALAMAT_MASA_SIMPAN)->assertForbidden();
    $browser->buka(ALAMAT_MASA_SIMPAN.'/tambah')->assertForbidden();
    expect(Permission::query()->where('name', 'like', '%:RetentionPeriod')->pluck('name')->all())->toEqualCanonicalizing(['ViewAny:RetentionPeriod', 'Create:RetentionPeriod']);
});

it('tetap menolak mengubah dan menghapus, walau izinnya dikarang', function () {
    $baris = ($this->catat)(3, '2027-01-01');
    $pengguna = User::factory()->create()->givePermissionTo(array_map(fn (string $aksi) => Permission::findOrCreate("{$aksi}:RetentionPeriod"), ['Update', 'Delete', 'DeleteAny', 'ForceDelete']));

    expect(array_filter(['update', 'delete', 'deleteAny', 'forceDelete'], fn (string $aksi): bool => $pengguna->can($aksi, $baris)))->toBe([]);
});

it('menjelaskan halaman kosong dan menyembunyikan tombol tambah bila belum ada jenis data', function () {
    ($this->pakaiModul)('tests/Fixtures/ModulFiktif/Kosong');

    ($this->masuk)('ViewAny', 'Create')->buka(ALAMAT_MASA_SIMPAN)->assertOk()
        ->assertSeeText('Belum ada modul yang mendaftarkan datanya')->assertDontSeeText('Belum diatur')->assertDontSee('/tambah', false);
});
