<?php

use App\Modules\Core\Enums\AuditEvent;
use App\Modules\Core\Services\AuditMask;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Modules\Core\ModelUjiAudit;

// NIK memakai kode wilayah 99, yang tidak ada.

/** Baris yang dianggap sudah tersimpan. Kejadian tidak membaca tabelnya. */
function modelUjiKejadian(): ModelUjiAudit
{
    return (new ModelUjiAudit)->setRawAttributes(['id' => 7], true);
}

it('hanya mencatat nilai kejadian yang ada di daftar izin', function () {
    $model = modelUjiKejadian();
    $model->auditInclude[] = 'peran';
    $rahasia = ['nik' => '9971030303030003', 'gaji' => 7_654_321, 'token' => 'token-fiktif', 'updated_at' => 'waktu-fiktif', 'asing' => 'nilai-asing', '9971030303030003' => 1];
    $model->recordAuditEvent('peran_diganti', ['peran' => 'Peran Satu', ...$rahasia], [
        'peran' => 'Peran Satu, Peran Dua', 'nama' => 'Budi 9971 0303 0303 0003', 'asing' => ['nilai-asing'],
    ]);

    $samar = AuditMask::MASK;
    $baris = DB::table('audits')->sole();
    expect($baris->event)->toBe('peran_diganti')
        ->and(json_decode($baris->old_values, true))->toEqual(['peran' => 'Peran Satu', 'nik' => $samar, 'gaji' => $samar, 'asing' => $samar, $samar => $samar])
        ->and(json_decode($baris->new_values, true))->toEqual(['peran' => 'Peran Satu, Peran Dua', 'nama' => $samar, 'asing' => $samar]);
});

it('mencatat kejadian dengan satu sisi nilai saja', function () {
    modelUjiKejadian()->recordAuditEvent('dibuka', new: ['nama' => 'Uji']);

    $baris = DB::table('audits')->sole();
    expect([$baris->old_values, $baris->new_values])->toBe(['{}', '{"nama": "Uji"}']);
});

it('menerima setiap nama di AuditEvent', function (AuditEvent $kejadian) {
    modelUjiKejadian()->recordAuditEvent($kejadian->value);

    expect(DB::table('audits')->sole()->event)->toBe($kejadian->value);
})->with(AuditEvent::cases());
