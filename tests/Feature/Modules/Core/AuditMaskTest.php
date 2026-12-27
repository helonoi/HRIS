<?php

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Services\AuditMask;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Contracts\Auditable;

// Semua NIK memakai kode wilayah 99, yang tidak ada.

/** Satu kolom yang nilainya boleh dicatat. */
class ModelUjiSamar extends Model implements Auditable
{
    use AuditsSafely;

    protected $table = 'uji_samar';

    protected $guarded = [];

    protected array $auditInclude = ['isi'];
}

/** Isi kolom di riwayat setelah nilainya disimpan. */
function isiTercatat(mixed $nilai, string $cast = 'string'): mixed
{
    (new ModelUjiSamar)->mergeCasts(['isi' => $cast])->forceFill(['isi' => $nilai])->save();

    return json_decode(DB::table('audits')->sole()->new_values, true)['isi'];
}

beforeEach(fn () => Schema::create('uji_samar', function (Blueprint $table) {
    $table->id();
    $table->text('isi')->nullable();
    $table->timestampsTz();
}));

it('menyamarkan nomor panjang di kolom yang diizinkan', function (mixed $nilai, string $cast = 'string') {
    expect(isiTercatat($nilai, $cast))->toBe(AuditMask::MASK);
})->with([
    'NIK' => ['9971030303030003'],
    'NIK di tengah teks' => ['Budi 9971030303030003, pindahan'],
    'menempel huruf' => ['NIK9971030303030003x'],
    'dipisah spasi' => ['9971 0303 0303 0003'],
    'dipisah titik' => ['9971.0303.0303.0003'],
    'dipisah strip' => ['9971-0303-0303-0003'],
    'pemisah campuran dan ganda' => ['99 71 - 03.03..0303 - 0003'],
    'spasi tanpa putus' => ["9971\u{00A0}0303\u{202F}0303\u{00A0}0003"],
    'tab dan baris baru' => ["9971\t0303\n0303\r\n0003"],
    'strip lain' => ["9971\u{2013}0303\u{2011}0303\u{2212}0003"],
    'karakter tak terlihat' => ["9971\u{200B}0303\u{00AD}0303\u{FEFF}0003"],
    'digit Arab' => ['٩٩٧١٠٣٠٣٠٣٠٣٠٠٠٣'],
    'digit lebar penuh' => ['９９７１０３０３０３０３０００３'],
    'tepat 13 digit' => ['9971030303030'],
    'bilangan bulat' => [9971030303030003, 'integer'],
    'bilangan pecahan' => [9971030303030003.0, 'float'],
    'bilangan pecahan yang dibulatkan' => [9971030303030000.0, 'float'],
    // Bentrok yang disengaja: lebih baik tersamarkan daripada NIK lolos.
    'dua tanggal berdampingan' => ['2027-01-15 2027-02-15'],
    'jam bertitik' => ['2026-12-27 10.15.30'],
]);

it('tetap mencatat nilai biasa di kolom yang diizinkan', function (mixed $nilai, string $cast = 'string', mixed $tercatat = null) {
    expect(isiTercatat($nilai, $cast))->toBe($tercatat ?? $nilai);
})->with([
    'tanggal' => ['2026-12-27'],
    'tanggal dengan jam' => ['2026-12-27 10:15:30'],
    'tanggal dengan mikrodetik dan zona' => ['2026-12-27 10:15:30.123456+07:00'],
    'tanggal ISO' => ['2026-12-27T10:15:30.123456Z'],
    'kolom tanggal' => ['2026-12-27 10:15:30', 'datetime'],
    'rentang tanggal dengan kata' => ['2027-01-15 sampai 2027-02-15'],
    'telepon 12 digit' => ['081299990000'],
    'telepon 12 digit bertanda strip' => ['0812-9999-0000'],
    'tepat 12 digit' => ['997103030303'],
    'dua nomor dipisah huruf' => ['997103 dan 030303 dan 0003'],
    'angka bulat' => [123456789012, 'integer'],
    'angka pecahan' => [1234.56, 'float'],
    'desimal' => ['1234567.89', 'decimal:2'],
    'benar atau salah' => [true, 'boolean'],
    'teks tanpa angka' => ['Cabang Fiktif - Lt. 3'],
]);

it('selalu menyamarkan kolom ber-cast JSON', function (string $cast, string $isi) {
    expect(isiTercatat(['isi' => $isi], $cast))->toBe(AuditMask::MASK)
        ->and(DB::scalar('select audits::text from audits'))->not->toContain($isi);
})->with(['array', 'json', 'json:unicode', 'object', 'collection'])->with(['NIK' => '9971030303030003', 'teks biasa' => 'Fiktif']);
