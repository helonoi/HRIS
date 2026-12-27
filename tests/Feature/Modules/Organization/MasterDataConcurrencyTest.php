<?php

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

/*
 * Data induk yang dinonaktifkan atau dihapus tepat saat orang lain memilihnya, dengan dua proses dan dua koneksi sungguhan.
 */

/** Perintah PHP yang bisa dijalankan kedua proses. Datanya dibaca di sana, dan masing-masing tabel hanya berisi satu baris. */
const PERINTAH_UJI_DATA_INDUK = [
    'nonaktifkan badan hukum' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(), false);',
    'nonaktifkan departemen' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Department::sole(), false);',
    'nonaktifkan jabatan' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Position::sole(), false);',
    'nonaktifkan golongan' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\JobGrade::sole(), false);',
    'aktifkan cabang' => 'app(App\Modules\Organization\Actions\SwitchMasterData::class)->handle(App\Modules\Organization\Models\Branch::sole(), true);',
    'tambah cabang' => 'app(App\Modules\Organization\Actions\SaveBranch::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(), "Uji Baru",
        App\Modules\Organization\Contracts\BranchTimeZone::Jakarta);',
    'tandai departemen' => 'app(App\Modules\Organization\Actions\MarkDepartment::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(),
        App\Modules\Organization\Models\Department::sole());',
    'tandai jabatan' => 'app(App\Modules\Organization\Actions\MarkPosition::class)->handle(App\Modules\Organization\Models\LegalEntity::sole(),
        App\Modules\Organization\Models\Position::sole());',
    'ubah golongan' => 'app(App\Modules\Organization\Actions\SetPositionGrade::class)->handle(App\Modules\Organization\Models\Position::sole(),
        App\Modules\Organization\Models\JobGrade::sole(), new DateTimeImmutable("2027-02-01"));',
    'hapus cabang' => 'app(App\Modules\Organization\Actions\DeleteMasterData::class)->handle(App\Modules\Organization\Models\Branch::sole());',
    'hapus departemen' => 'app(App\Modules\Organization\Actions\DeleteMasterData::class)->handle(App\Modules\Organization\Models\Department::sole());',
    'hapus jabatan' => 'app(App\Modules\Organization\Actions\DeleteMasterData::class)->handle(App\Modules\Organization\Models\Position::sole());',
];

beforeEach(function () {
    // Keluar dari transaksi tes, supaya proses lain melihat datanya. RefreshDatabase mengosongkan database sesudahnya.
    DB::rollBack();
    DB::transaction(function () {
        Branch::factory()->create(['is_active' => false]);
        Department::factory()->create();
        PositionGrade::factory()->create();
    });
});

it('menolak orang kedua bila pilihannya bertentangan dengan orang pertama yang belum selesai', function (string $pertama, string $kedua, string $alasan) {
    $hasil = AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_DATA_INDUK[$pertama]), PERINTAH_UJI_DATA_INDUK[$kedua]);

    expect($hasil)->toStartWith("MasterDataRejected 0 {$alasan}");
})->with([
    ['nonaktifkan badan hukum', 'tambah cabang', 'Badan hukum ini nonaktif'],
    ['nonaktifkan badan hukum', 'aktifkan cabang', 'Badan hukum ini nonaktif'],
    ['nonaktifkan badan hukum', 'tandai departemen', 'Badan hukum ini nonaktif'],
    ['nonaktifkan departemen', 'tandai departemen', 'Departemen ini nonaktif'],
    ['nonaktifkan jabatan', 'tandai jabatan', 'Jabatan ini nonaktif'],
    ['nonaktifkan golongan', 'ubah golongan', 'Golongan ini nonaktif'],
    ['tambah cabang', 'nonaktifkan badan hukum', 'Badan hukum ini masih punya cabang aktif.'],
    ['aktifkan cabang', 'nonaktifkan badan hukum', 'Badan hukum ini masih punya cabang aktif.'],
]);

it('menahan penonaktifan sampai orang yang sedang memilih datanya selesai', function (string $pertama, string $kedua) {
    expect(AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_DATA_INDUK[$pertama]), PERINTAH_UJI_DATA_INDUK[$kedua]))->toBe('DITERIMA');
})->with([
    ['tandai departemen', 'nonaktifkan badan hukum'],
    ['tandai departemen', 'nonaktifkan departemen'],
    ['tandai jabatan', 'nonaktifkan jabatan'],
    ['ubah golongan', 'nonaktifkan golongan'],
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
    ['tandai departemen', LegalEntityDepartment::class, 'legal_entities'],
    ['tandai departemen', LegalEntityDepartment::class, 'departments'],
    ['ubah golongan', PositionGrade::class, 'job_grades'],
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

/** Dua penanda untuk departemen dan jabatan yang sama. Yang dipakai hanya penanda kedua, bersama cabangnya. */
function perintahTempatkanDataInduk(): string
{
    AlatUjiOrganisasi::buatTabelPenempatan();
    [$cabang, $departemen, $jabatan] = [Branch::query()->sole(), Department::query()->sole(), Position::query()->sole()];

    foreach ([LegalEntity::factory()->create(['is_active' => false]), $cabang->legalEntity] as $badan) {
        LegalEntityDepartment::factory()->for($badan)->for($departemen)->create();
        LegalEntityPosition::factory()->for($badan)->for($jabatan)->create();
    }

    return "DB::table('uji_penempatan')->insert(['legal_entity_id' => {$cabang->legal_entity_id}, 'branch_id' => {$cabang->id},
        'department_id' => {$departemen->id}, 'position_id' => {$jabatan->id}]);";
}

it('menolak penghapusan data yang mulai dipakai tepat saat dihapus, tanpa menghilangkan apa pun', function (string $hapus, string $jenis) {
    $tempatkan = perintahTempatkanDataInduk();
    $sebelum = AlatUjiOrganisasi::isiDataInduk();

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval($tempatkan), PERINTAH_UJI_DATA_INDUK[$hapus]))
        ->toStartWith("MasterDataRejected 0 {$jenis} ini masih dirujuk data lain, jadi tidak bisa dihapus.")
        ->and(AlatUjiOrganisasi::isiDataInduk())->toBe($sebelum);
})->with([['hapus cabang', 'Cabang'], ['hapus departemen', 'Departemen'], ['hapus jabatan', 'Jabatan']]);

it('menolak pemakaian data yang sedang dihapus orang lain', function (string $hapus) {
    $tempatkan = perintahTempatkanDataInduk();

    expect(AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_DATA_INDUK[$hapus]), $tempatkan))->toContain('23503')
        ->and(DB::table('uji_penempatan')->count())->toBe(0);
})->with(['hapus cabang', 'hapus departemen', 'hapus jabatan']);

it('menghapus juga penanda yang baru dibuat orang lain tepat sebelum datanya dihapus', function (string $tandai, string $hapus) {
    expect(AlatUjiOrganisasi::bersamaan(fn () => eval(PERINTAH_UJI_DATA_INDUK[$tandai]), PERINTAH_UJI_DATA_INDUK[$hapus]))->toBe('DITERIMA');
})->with([['tandai departemen', 'hapus departemen'], ['tandai jabatan', 'hapus jabatan'], ['ubah golongan', 'hapus jabatan']]);

it('menahan orang yang mau memakai data sejak penghapusannya dimulai', function () {
    LegalEntityDepartment::factory()->for(Department::query()->sole())->create();
    $galat = null;
    LegalEntityDepartment::deleting(function () use (&$galat) {
        $galat = AlatUjiOrganisasi::galatKoneksiLain('select from departments for key share nowait');
    });
    eval(PERINTAH_UJI_DATA_INDUK['hapus departemen']);

    expect($galat)->toBe('55P03');
});

it('menyisakan jabatan yang sah saat penolakannya ditangkap dan transaksi terluarnya tetap diselesaikan', function () {
    eval(perintahTempatkanDataInduk());
    $sebelum = AlatUjiOrganisasi::isiDataInduk();

    // Syarat golongan diperiksa saat commit, jadi riwayat yang batal dihapus tidak boleh ikut diperiksa.
    DB::transaction(fn () => expect(fn () => eval(PERINTAH_UJI_DATA_INDUK['hapus jabatan']))->toThrow(MasterDataRejected::class));

    expect(AlatUjiOrganisasi::isiDataInduk())->toBe($sebelum);
});
