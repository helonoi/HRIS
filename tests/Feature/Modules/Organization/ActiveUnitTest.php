<?php

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\LegalEntityDepartment;
use App\Modules\Organization\Models\LegalEntityPosition;
use App\Modules\Organization\Models\PositionGrade;
use App\Modules\Organization\Services\MasterData;
use Illuminate\Database\Eloquent\Model;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Unit yang boleh dipakai penempatan baru. Kuncinya diuji di SaveEmployeeAssignmentConcurrencyTest.
 */

beforeEach(function () {
    $this->unit = AlatUjiPenempatan::unit();
    $this->periksa = fn (array $isi = []) => MasterData::requireActiveUnit(...[...$this->unit, ...$isi]);
    // Lewat baris yang dibaca ulang, supaya model yang diperiksa sudah basi dan masih mengaku aktif.
    $this->aktifkan = fn (Model $data, bool $aktif) => $data->newQuery()->findOrFail($data->getKey())->forceFill(['is_active' => $aktif])->save();
});

it('menolak unit yang nonaktif, dan menerimanya lagi setelah diaktifkan', function (string $unit, string $jenis) {
    ($this->aktifkan)($this->unit[$unit], false);
    expect($this->periksa)->toThrow(MasterDataRejected::class, "{$jenis} ini nonaktif atau sudah dihapus");

    ($this->aktifkan)($this->unit[$unit], true);
    expect($this->periksa)->not->toThrow(MasterDataRejected::class);
})->with([['legalEntity', 'Badan hukum'], ['branch', 'Cabang'], ['department', 'Departemen'], ['position', 'Jabatan']]);

it('menolak departemen dan jabatan yang penandanya nonaktif, walau aktif di badan hukum lain', function (string $model, string $unit, string $jenis) {
    $penanda = $model::query()->where('legal_entity_id', $this->unit['legalEntity']->id)->sole();
    $model::factory()->create(["{$unit}_id" => $this->unit[$unit]->id]);
    ($this->aktifkan)($penanda, false);
    expect($this->periksa)->toThrow(MasterDataRejected::class, "{$jenis} ini tidak dipakai di badan hukum itu, atau penandanya nonaktif.");

    ($this->aktifkan)($penanda, true);
    expect($this->periksa)->not->toThrow(MasterDataRejected::class);
})->with([[LegalEntityDepartment::class, 'department', 'Departemen'], [LegalEntityPosition::class, 'position', 'Jabatan']]);

it('menolak cabang, departemen, dan jabatan yang tidak dipakai badan hukum itu', function (string $unit, string $pesan) {
    $lain = match ($unit) {
        'branch' => AlatUjiPenempatan::unit()['branch'],
        'department' => Department::factory()->create(),
        'position' => PositionGrade::factory()->create()->position,
    };

    expect(fn () => ($this->periksa)([$unit => $lain]))->toThrow(MasterDataRejected::class, $pesan);
})->with([
    ['branch', 'Cabang ini milik badan hukum lain.'],
    ['department', 'Departemen ini tidak dipakai di badan hukum itu'],
    ['position', 'Jabatan ini tidak dipakai di badan hukum itu'],
]);

it('memeriksa pemilik cabang menurut database, bukan menurut model yang diterima', function () {
    $basi = clone $this->unit['branch'];
    $this->unit['branch']->forceFill(['legal_entity_id' => AlatUjiPenempatan::unit()['legalEntity']->id])->save();

    expect(fn () => ($this->periksa)(['branch' => $basi]))->toThrow(MasterDataRejected::class, 'Cabang ini milik badan hukum lain.');
});
