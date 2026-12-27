<?php

use App\Modules\Organization\Models\Branch;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Data induk yang dinonaktifkan tepat saat orang lain memilihnya, dengan dua proses dan dua koneksi sungguhan.
 */

/** Perintah PHP yang bisa dijalankan kedua proses. Datanya dibaca di sana, dan hanya ada satu badan hukum dan satu cabang. */
const PERINTAH_UJI_DATA_INDUK = [
    'nonaktifkan badan hukum' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(), false);',
    'aktifkan cabang' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Branch::sole(), true);',
    'tambah cabang' => 'app(App\Modules\Organization\Actions\SaveBranch::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(), "Uji Baru",
        App\Modules\Organization\Contracts\BranchTimeZone::Jakarta);',
];

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    Branch::factory()->create(['is_active' => false]);
});

it('menolak orang kedua bila pilihannya bertentangan dengan orang pertama yang belum selesai', function (string $pertama, string $kedua, string $alasan) {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_DATA_INDUK[$pertama]), PERINTAH_UJI_DATA_INDUK[$kedua]);

    expect($hasil)->toStartWith("MasterDataRejected 0 {$alasan}");
})->with([
    ['nonaktifkan badan hukum', 'tambah cabang', 'Badan hukum ini nonaktif'],
    ['nonaktifkan badan hukum', 'aktifkan cabang', 'Badan hukum ini nonaktif'],
    ['tambah cabang', 'nonaktifkan badan hukum', 'Badan hukum ini masih punya cabang aktif.'],
    ['aktifkan cabang', 'nonaktifkan badan hukum', 'Badan hukum ini masih punya cabang aktif.'],
]);

it('memegang kunci pilihannya sampai datanya tersimpan, juga tanpa transaksi dari pemanggilnya', function (string $perintah, string $model, string $tabel) {
    $galat = null;
    // Tepat sesudah pilihannya diperiksa dan sebelum barisnya disimpan.
    $model::creating(function () use ($tabel, &$galat) {
        $galat = AlatUjiOrganisasi::galatKoneksiLain("select from {$tabel} for no key update nowait");
    });
    eval(PERINTAH_UJI_DATA_INDUK[$perintah]);

    expect($galat)->toBe('55P03');
})->with([
    ['tambah cabang', Branch::class, 'legal_entities'],
]);

it('tidak menahan pemeriksaan foreign key selama cabang diaktifkan', function () {
    $galat = 'belum diperiksa';
    // Kunci yang diambil PostgreSQL di baris cabang saat badan hukumnya dihapus. Bila tertahan, keduanya bisa saling menunggu.
    Branch::updating(function () use (&$galat) {
        $galat = AlatUjiOrganisasi::galatKoneksiLain('select from branches for key share nowait');
    });
    eval(PERINTAH_UJI_DATA_INDUK['aktifkan cabang']);

    expect($galat)->toBeNull();
});
