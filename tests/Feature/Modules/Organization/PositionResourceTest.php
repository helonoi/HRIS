<?php

// Semua pengguna, peran, badan hukum, jabatan, dan golongan di sini karangan.

use App\Modules\Organization\Actions\ChangeLegalEntityMarks;
use App\Modules\Organization\Filament\Resources\Positions\Pages\CreatePosition;
use App\Modules\Organization\Filament\Resources\Positions\Pages\EditPosition;
use App\Modules\Organization\Filament\Resources\Positions\Pages\ListPositions;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\LegalEntity;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\PositionGrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->travelTo('2027-03-10 12:00:00');
    [$this->satu, $this->dua, $this->tiga] = array_map(fn (string $nama) => LegalEntity::factory()->create(['name' => $nama]), ['Badan Satu', 'Badan Dua', 'Badan Tiga']);
    [$this->rendah, $this->tinggi] = array_map(fn (int $urutan) => JobGrade::factory()->create(['name' => "Golongan {$urutan}", 'rank' => $urutan]), [1, 2]);
    $this->jabatan = PositionGrade::factory()->for($this->rendah)->for(Position::factory()->state(['name' => 'Uji Satu']))->create()->position;
    $this->alamatUbah = "/admin/jabatan/{$this->jabatan->id}/ubah";
    $this->isian = ['data.name' => 'Uji Dua', 'data.job_grade_id' => $this->tinggi->id, 'data.effective_from' => '2027-04-01'];
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:Position", $izin));
    $this->pemakai = fn (Position $jabatan): array => $jabatan->fresh()->legalEntities->pluck('name')->all();
});

it('menambah jabatan beserta golongan pertama dan badan hukumnya, lalu mengubahnya', function () {
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/jabatan/tambah')->assertOk()->assertSeeTextInOrder(['Golongan 2', 'Golongan 1', 'Badan Dua', 'Badan Satu', 'Badan Tiga'])->assertDontSeeText('Buat & buat lainnya');
    $browser->panggil(CreatePosition::class, 'create', [...$this->isian, 'data.name' => ' Uji  Dua ', 'data.legal_entity_ids' => [(string) $this->satu->id, (string) $this->dua->id]])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/jabatan'));
    $baru = Position::query()->where('name', 'Uji Dua')->sole();
    $golongan = PositionGrade::query()->where('position_id', $baru->id)->sole();
    expect([$golongan->job_grade_id, $golongan->effective_from->format('Y-m-d')])->toBe([$this->tinggi->id, '2027-04-01'])->and(($this->pemakai)($baru))->toBe(['Badan Dua', 'Badan Satu']);

    // Penanda milik jabatan lain di badan hukum yang sama tidak boleh ikut dilepas.
    $milikLain = LegalEntityPosition::factory()->for($this->dua)->create();

    $browser->buka("/admin/jabatan/{$baru->id}/ubah")->assertOk()->assertDontSeeText('Golongan berlaku mulai');
    $browser->panggil(EditPosition::class, 'save', ['data.name' => 'Uji Baru', 'data.legal_entity_ids' => [(string) $this->satu->id, (string) $this->tiga->id]])
        ->assertJsonPath('components.0.effects.redirect', url('/admin/jabatan'));

    $browser->buka('/admin/jabatan')->assertOk()->assertSeeTextInOrder(['Nama', 'Golongan sekarang', 'Dipakai di', 'Status',
        'Uji Baru', 'Belum berlaku', 'Badan Satu', 'Badan Tiga', 'Aktif', 'Ubah', 'Uji Satu', 'Golongan 1', 'Belum dipakai', 'Aktif', 'Ubah']);
    $lepas = LegalEntityPosition::query()->where(['legal_entity_id' => $this->dua->id, 'position_id' => $baru->id])->sole();
    expect($milikLain->fresh()->is_active)->toBeTrue()->and(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['name' => 'Uji Dua', 'is_active' => true]], ['updated', ['name' => 'Uji Dua'], ['name' => 'Uji Baru']],
    ])->and(AlatUjiOrganisasi::riwayat($lepas))->toEqual([
        ['created', [], ['legal_entity_id' => $this->dua->id, 'position_id' => $baru->id, 'is_active' => true]],
        ['updated', ['is_active' => true], ['is_active' => false]],
    ]);
});

it('menampilkan alasan isian ditolak di isiannya, dan tidak menyimpan sebagian', function (array $isian, string $kolom, string $pesan) {
    $this->rendah->forceFill(['is_active' => false])->save();
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/jabatan/tambah')->assertDontSeeText('Golongan 1');
    $isian = array_map(fn (mixed $isi): mixed => $isi === 'golongan nonaktif' ? $this->rendah->id : $isi, $isian);
    $browser->panggil(CreatePosition::class, 'create', [...$this->isian, ...$isian])->assertOk();

    expect($browser->galat(CreatePosition::class))->toBe([$kolom => [$pesan]])->and(Position::query()->count())->toBe(1);
})->with([
    'nama kosong' => [['data.name' => ''], 'data.name', 'Nama wajib diisi.'],
    'nama kembar' => [['data.name' => ' uji  SATU '], 'data.name', 'Nama jabatan ini sudah dipakai.'],
    'tanpa golongan' => [['data.job_grade_id' => null], 'data.job_grade_id', 'Golongan wajib diisi.'],
    'golongan nonaktif' => [['data.job_grade_id' => 'golongan nonaktif'], 'data.job_grade_id', 'Golongan yang dipilih tidak terdaftar.'],
    'tanpa tanggal' => [['data.effective_from' => null], 'data.effective_from', 'Golongan berlaku mulai wajib diisi.'],
    'badan hukum karangan' => [['data.legal_entity_ids' => ['0']], 'data.legal_entity_ids.0', 'Dipakai di badan hukum yang dipilih tidak terdaftar.'],
]);

it('tidak menyimpan jabatannya bila badan hukumnya ditolak', function () {
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/jabatan/tambah');
    // Orang lain menonaktifkan badan hukumnya tepat sesudah pilihannya diperiksa.
    Position::created(fn () => $this->satu->forceFill(['is_active' => false])->save());
    $browser->panggil(CreatePosition::class, 'create', [...$this->isian, 'data.legal_entity_ids' => [(string) $this->satu->id]])->assertOk();

    expect($browser->galat(CreatePosition::class))->toBe(['data.legal_entity_ids' => ['Badan hukum ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.']])
        ->and(Position::query()->count())->toBe(1);
});

it('membaca golongan sekarang menurut hari ini di WIT, dalam satu query untuk semua baris', function () {
    PositionGrade::factory()->for($this->tinggi)->for($this->jabatan)->create(['effective_from' => '2027-03-11']);
    PositionGrade::factory()->count(3)->create();
    $this->travelTo('2027-03-10 14:59:59');
    $browser = ($this->masuk)('ViewAny');
    $browser->buka('/admin/jabatan')->assertSeeTextInOrder(['Uji Satu', 'Golongan 1']);

    // Pukul 00.00 WIT tanggal 11.
    $this->travelTo('2027-03-10 15:00:00');
    DB::enableQueryLog();
    $browser->buka('/admin/jabatan')->assertSeeTextInOrder(['Uji Satu', 'Golongan 2']);
    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '"position_grades"')))->toHaveCount(1);
});

it('tidak menimpa perubahan orang lain sesudah halamannya dibuka', function () {
    $browser = ($this->masuk)('ViewAny', 'Update');
    $browser->buka($this->alamatUbah);
    $this->jabatan->forceFill(['name' => 'Uji Lain'])->save();
    app(ChangeLegalEntityMarks::class)->handle($this->jabatan, [], [$this->dua->id]);
    $browser->panggil(EditPosition::class, 'save', ['data.legal_entity_ids' => [(string) $this->tiga->id]])->assertOk();

    expect($this->jabatan->fresh()->name)->toBe('Uji Lain')->and(($this->pemakai)($this->jabatan))->toBe(['Badan Dua', 'Badan Tiga']);
    // Isi semula hanya boleh datang dari server.
    $browser->panggil(EditPosition::class, 'save', ['opened.name' => 'Karangan'])->assertServerError();
});

it('menampilkan pesan, bukan galat, bila jabatannya nonaktif atau masih dipakai', function () {
    $dipakai = Position::query()->findOrFail(EmployeeAssignment::factory()->create()->position_id);
    $browser = ($this->masuk)('ViewAny', 'Update', 'Delete');
    $browser->buka('/admin/jabatan');
    expect(AlatUjiOrganisasi::tekan($browser, ListPositions::class, 'delete', $dipakai))
        ->toBe(['Tidak ada yang berubah', 'Jabatan ini masih dirujuk data lain, jadi tidak bisa dihapus. Nonaktifkan saja.'])
        ->and($dipakai->fresh())->not->toBeNull();

    $this->jabatan->forceFill(['is_active' => false])->save();
    $browser->buka($this->alamatUbah);
    $browser->panggil(EditPosition::class, 'save', ['data.name' => 'Uji Baru', 'data.legal_entity_ids' => [(string) $this->satu->id]])->assertOk();
    expect($browser->galat(EditPosition::class))->toBe(['data.legal_entity_ids' => ['Jabatan ini nonaktif atau sudah dihapus, jadi tidak bisa dipakai untuk perubahan baru.']])
        ->and($this->jabatan->fresh()->name)->toBe('Uji Satu');
});
