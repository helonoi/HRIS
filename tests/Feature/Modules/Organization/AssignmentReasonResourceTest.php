<?php

// Semua pengguna, peran, dan alasan tambahan di sini karangan. Alasan bawaan berasal dari migrasi.

use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\CreateAssignmentReason;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\EditAssignmentReason;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\ListAssignmentReasons;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\EmployeeAssignment;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

beforeEach(function () {
    $this->bawaan = fn (AssignmentReasonCode $kode): AssignmentReason => AssignmentReason::query()->where('code', $kode)->sole();
    $this->masuk = fn (string ...$izin): PeramburUji => AlatUjiOrganisasi::masukDenganIzin($this, ...array_map(fn (string $aksi) => "{$aksi}:AssignmentReason", $izin));
});

it('menambah dan mengganti nama alasan lewat Action, dengan petunjuk larangan di formulirnya', function () {
    $petunjuk = 'Jangan menulis kondisi kesehatan atau nama orang.';
    $browser = ($this->masuk)('ViewAny', 'Create', 'Update');
    $browser->buka('/admin/alasan-perubahan/tambah')->assertOk()->assertSeeText($petunjuk)->assertDontSeeText('Buat & buat lainnya');
    $browser->panggil(CreateAssignmentReason::class, 'create', ['data.name' => ' AA  Uji '])->assertJsonPath('components.0.effects.redirect', url('/admin/alasan-perubahan'));
    $baru = AssignmentReason::query()->where('name', 'AA Uji')->sole();

    $browser->buka("/admin/alasan-perubahan/{$baru->id}/ubah")->assertOk()->assertSeeText($petunjuk);
    $browser->panggil(EditAssignmentReason::class, 'save', ['data.name' => 'AA Baru', 'data.code' => 'promotion'])->assertJsonPath('components.0.effects.redirect', url('/admin/alasan-perubahan'));

    $browser->buka('/admin/alasan-perubahan')->assertOk()->assertSeeTextInOrder(['Nama', 'Jenis', 'Status', 'AA Baru', 'Tambahan', 'Aktif', 'Ubah', 'Bawaan']);
    expect(AlatUjiOrganisasi::riwayat($baru))->toEqual([
        ['created', [], ['name' => 'AA Uji', 'is_active' => true]], ['updated', ['name' => 'AA Uji'], ['name' => 'AA Baru']],
    ]);
});

it('menampilkan alasan isian ditolak di isiannya', function (string $nama, string $pesan) {
    AssignmentReason::factory()->create(['name' => 'Uji Satu']);
    $browser = ($this->masuk)('ViewAny', 'Create');
    $browser->buka('/admin/alasan-perubahan/tambah');
    $browser->panggil(CreateAssignmentReason::class, 'create', ['data.name' => $nama])->assertOk();

    expect($browser->galat(CreateAssignmentReason::class))->toBe(['data.name' => [$pesan]])->and(AssignmentReason::query()->count())->toBe(11);
})->with([['', 'Nama wajib diisi.'], [' uji  SATU ', 'Nama alasan ini sudah dipakai.']]);

it('tidak menawarkan ganti nama dan hapus untuk alasan bawaan, juga bila dipaksa', function () {
    $browser = ($this->masuk)('ViewAny', 'View', 'Create', 'Update', 'Delete');
    $browser->buka('/admin/alasan-perubahan')->assertOk()->assertSeeText('Nonaktifkan')->assertDontSeeText(['Ubah', 'Hapus']);

    foreach (AssignmentReason::query()->get() as $alasan) {
        expect(AlatUjiOrganisasi::tekan($browser, ListAssignmentReasons::class, 'delete', $alasan))->toBe([]);
        $browser->buka("/admin/alasan-perubahan/{$alasan->id}/ubah")->assertForbidden();
        $browser->buka('/admin/alasan-perubahan');
    }

    expect(AssignmentReason::query()->whereNotNull('code')->count())->toBe(10);
});

it('menolak menonaktifkan alasan yang dipakai sistem dengan pesan, dan menerima alasan bawaan lain', function () {
    $browser = ($this->masuk)('ViewAny', 'Update');
    $tekan = function (AssignmentReasonCode $kode) use ($browser): array {
        $browser->buka('/admin/alasan-perubahan');

        return [...AlatUjiOrganisasi::tekan($browser, ListAssignmentReasons::class, 'deactivate', ($this->bawaan)($kode)), ($this->bawaan)($kode)->is_active];
    };
    $ditolak = ['Tidak ada yang berubah', 'Alasan ini dipakai sistem, jadi tidak bisa dinonaktifkan.', true];

    foreach ([AssignmentReasonCode::InitialPlacement, AssignmentReasonCode::TemporaryAssignment, AssignmentReasonCode::TemporaryAssignmentEnd, AssignmentReasonCode::DataCorrection] as $kode) {
        expect($tekan($kode))->toBe($ditolak);
    }

    expect($tekan(AssignmentReasonCode::Promotion))->toBe(['Dinonaktifkan', false]);
});

it('menampilkan pesan, bukan galat, bila alasannya sudah pernah dipakai', function () {
    $dipakai = AssignmentReason::factory()->create();
    EmployeeAssignment::factory()->create(['reason_id' => $dipakai->id]);
    $browser = ($this->masuk)('ViewAny', 'Delete');
    $browser->buka('/admin/alasan-perubahan');

    expect(AlatUjiOrganisasi::tekan($browser, ListAssignmentReasons::class, 'delete', $dipakai))
        ->toBe(['Tidak ada yang berubah', 'Alasan ini sudah pernah dipakai, jadi hanya bisa dinonaktifkan.'])
        ->and($dipakai->fresh())->not->toBeNull();
});
