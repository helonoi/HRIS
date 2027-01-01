<?php

// Semua pengguna, peran, jabatan, dan golongan di sini karangan.

use App\Modules\Organization\Filament\Resources\Positions\RelationManagers\GradesRelationManager;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;

const ISIAN_GOLONGAN = 'mountedActions.0.data';

beforeEach(function () {
    $this->travelTo('2027-03-10 14:30:00');
    [$this->rendah, $this->tinggi] = array_map(fn (int $urutan) => JobGrade::factory()->create(['name' => "Golongan {$urutan}", 'rank' => $urutan]), [1, 2]);
    $this->jabatan = PositionGrade::factory()->for($this->rendah)->create(['effective_from' => '2027-01-01'])->position;
    $this->alamat = "/admin/jabatan/{$this->jabatan->id}/ubah";
    $this->browser = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Position', 'Update:Position');
    $this->bukaIsian = function (): void {
        $this->browser->buka($this->alamat)->assertOk();
        $this->browser->panggil(GradesRelationManager::class, 'mountAction', [], ['create', [], ['table' => true]])->assertOk();
    };
    $this->isi = fn (string $method, array $isian): TestResponse => $this->browser->panggil(GradesRelationManager::class, $method,
        array_combine(array_map(fn (string $kolom): string => ISIAN_GOLONGAN.".{$kolom}", array_keys($isian)), $isian))->assertOk();
    $this->riwayat = fn (): array => $this->jabatan->grades()->orderBy('effective_from')->get()
        ->map(fn (PositionGrade $g): array => [$g->effective_from->format('Y-m-d'), $g->job_grade_id])->all();
});

it('menampilkan riwayatnya, termasuk yang dibatalkan, dan menambah perubahan untuk nanti tanpa konfirmasi rentang', function () {
    PositionGrade::factory()->for($this->jabatan)->for($this->tinggi)->create(['effective_from' => '2027-02-01', 'voided_at' => now()]);
    ($this->bukaIsian)();
    ($this->isi)('$refresh', ['effective_from' => '2027-06-01'])->assertDontSee(['Berlaku mundur', 'buat lainnya']);
    ($this->isi)('callMountedAction', ['job_grade_id' => $this->tinggi->id]);

    expect($this->browser->galat(GradesRelationManager::class))->toBe([]);
    $this->browser->buka($this->alamat)->assertSeeTextInOrder(['Riwayat golongan', '1 Juni 2027', 'Golongan 2', '1 Februari 2027', 'Golongan 2', 'Dibatalkan', '1 Januari 2027', 'Golongan 1']);
    expect(AlatUjiOrganisasi::riwayat($this->jabatan->grades()->where('effective_from', '2027-06-01')->sole()))
        ->toEqual([['created', [], ['position_id' => $this->jabatan->id, 'job_grade_id' => $this->tinggi->id, 'effective_from' => '2027-06-01']]]);
});

it('menampilkan rentang perubahan yang berlaku mundur, dan baru menyimpannya sesudah disetujui', function (string $tanggal, string $kunci, string $kalimat) {
    PositionGrade::factory()->for($this->jabatan)->for($this->tinggi)->create(['effective_from' => '2027-02-15', 'voided_at' => now()]);
    PositionGrade::factory()->for($this->jabatan)->for($this->tinggi)->create(['effective_from' => '2027-03-01']);
    // Milik jabatan lain, jadi tidak membatasi rentangnya.
    PositionGrade::factory()->count(2)->sequence(['effective_from' => '2027-02-10'], ['effective_from' => '2027-03-08'])->create();
    ($this->bukaIsian)();
    ($this->isi)('$refresh', ['job_grade_id' => $this->tinggi->id, 'effective_from' => $tanggal])->assertSee($kalimat);
    ($this->isi)('callMountedAction', []);
    expect($this->browser->galat(GradesRelationManager::class))->toBe([ISIAN_GOLONGAN.'.confirmed_range' => ['Periksa rentang tanggalnya, lalu setujui.']])
        ->and($this->jabatan->grades()->count())->toBe(3);

    ($this->isi)('callMountedAction', ['confirmed_range' => $kunci]);
    expect($this->browser->galat(GradesRelationManager::class))->toBe([])->and(($this->riwayat)())->toContain([$tanggal, $this->tinggi->id]);
})->with([
    'sampai perubahan berikutnya' => ['2027-02-01', '2027-02-01/2027-02-28', 'Berlaku mulai 1 Februari 2027 sampai 28 Februari 2027 saja, karena sesudah itu sudah ada perubahan lain.'],
    'tanpa batas akhir' => ['2027-03-05', '2027-03-05/', 'Berlaku mulai 5 Maret 2027 dan seterusnya, karena tidak ada perubahan berikutnya.'],
]);

it('meminta konfirmasi lagi bila rentangnya berubah sesudah disetujui', function () {
    ($this->bukaIsian)();
    ($this->isi)('$refresh', ['job_grade_id' => $this->tinggi->id, 'effective_from' => '2027-02-01', 'confirmed_range' => '2027-02-01/']);
    PositionGrade::factory()->count(2)->for($this->jabatan)->for($this->tinggi)->sequence(['effective_from' => '2027-04-01'], ['effective_from' => '2027-03-01'])->create();
    ($this->isi)('callMountedAction', []);

    expect($this->browser->galat(GradesRelationManager::class))->toBe([ISIAN_GOLONGAN.'.confirmed_range' => ['Rentang tanggalnya berubah. Periksa lagi, lalu setujui.']])
        ->and($this->jabatan->grades()->count())->toBe(3);
    ($this->isi)('callMountedAction', ['confirmed_range' => '2027-02-01/2027-02-28']);
    expect($this->browser->galat(GradesRelationManager::class))->toBe([])->and($this->jabatan->grades()->count())->toBe(4);
});

it('menghitung berlaku mundur menurut hari ini di WIT', function (string $sekarang, array $galat) {
    ($this->bukaIsian)();
    $this->travelTo($sekarang);
    ($this->isi)('callMountedAction', ['job_grade_id' => $this->tinggi->id, 'effective_from' => '2027-03-10']);

    expect(array_keys($this->browser->galat(GradesRelationManager::class)))->toBe($galat);
})->with([
    'masih tanggal 10 di WIT' => ['2027-03-10 14:59:59', []],
    'sudah tanggal 11 di WIT' => ['2027-03-10 15:00:00', [ISIAN_GOLONGAN.'.confirmed_range']],
]);

it('menampilkan alasan ditolak di isiannya', function () {
    $this->rendah->forceFill(['is_active' => false])->save();
    ($this->bukaIsian)();
    ($this->isi)('callMountedAction', ['job_grade_id' => $this->tinggi->id]);
    expect($this->browser->galat(GradesRelationManager::class))->toBe([ISIAN_GOLONGAN.'.effective_from' => ['Berlaku mulai wajib diisi.']]);

    ($this->isi)('callMountedAction', ['effective_from' => '2027-01-01', 'confirmed_range' => '2027-01-01/']);
    expect($this->browser->galat(GradesRelationManager::class))
        ->toBe([ISIAN_GOLONGAN.'.effective_from' => ['Golongan jabatan ini sudah diubah pada tanggal yang sama. Koreksi perubahan yang sudah ada.']]);

    ($this->isi)('callMountedAction', ['job_grade_id' => $this->rendah->id, 'effective_from' => '2027-06-01']);
    expect($this->browser->galat(GradesRelationManager::class))->toBe([ISIAN_GOLONGAN.'.job_grade_id' => ['Golongan yang dipilih tidak terdaftar.']])
        ->and($this->jabatan->grades()->count())->toBe(1);
});
