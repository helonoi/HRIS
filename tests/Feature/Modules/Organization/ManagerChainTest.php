<?php

use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use App\Modules\Organization\Services\ManagerChain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Pemeriksa lingkaran atasan. Penempatannya ditulis langsung ke tabel, supaya riwayat apa pun bisa dibuat.
 */

/** Hari pertama lingkaran yang disebut di penolakan, atau null bila rantainya tidak melingkar. */
function melingkarSejak(int $karyawan): ?string
{
    try {
        ManagerChain::requireNoLoop($karyawan);
    } catch (AssignmentRejected $galat) {
        expect(preg_match('/^Rantai atasan karyawan ini melingkar mulai (\d+ \w+ \d{4}), karena salah satu atasan di atasnya juga menjadi bawahannya\. '
            .'Pilih atasan lain, atau ubah dulu atasan orang di atasnya\.$/D', $galat->getMessage(), $cocok))->toBe(1, $galat->getMessage());

        return CarbonImmutable::createFromLocaleFormat('!j F Y', 'id', $cocok[1])->format('Y-m-d');
    }

    return null;
}

beforeEach(function () {
    // Penelusuran yang tidak pernah berhenti menjadi tes yang gagal, bukan tes yang menggantung.
    DB::statement("set local statement_timeout = '10s'");
    $this->dasar = EmployeeAssignment::factory()->raw();
    $this->kosong = EmployeeAssignment::factory()->exited()->raw();
    $this->orang = fn (int $jumlah): array => Employee::factory()->count($jumlah)->create()->modelKeys();
    // Semua orang memakai unit yang sama, karena yang diuji di sini hanya atasannya.
    $this->tulis = fn (int $siapa, ?int $atasan, string $tanggal = '2027-01-01', string $status = 'active', bool $batal = false): int => DB::table('employee_assignments')->insertGetId([
        ...(in_array($status, ['exited', 'did_not_join'], true) ? $this->kosong : [...$this->dasar, 'manager_id' => $atasan]),
        'employee_id' => $siapa, 'effective_from' => $tanggal, 'status' => $status, 'voided_at' => $batal ? now() : null, 'created_at' => now(),
    ]);
    $this->batalkan = fn (int $baris) => DB::table('employee_assignments')->where('id', $baris)->update(['voided_at' => now()]);
});

it('menerima rantai yang lurus, bercabang, dan karyawan tanpa penempatan', function () {
    [$puncak, $kiri, $kanan, $bawah, $baru] = ($this->orang)(5);
    ($this->tulis)($puncak, null);
    ($this->tulis)($kiri, $puncak);
    ($this->tulis)($kanan, $puncak);
    ($this->tulis)($bawah, $kiri);
    // Bertukar tempat dengan atasannya, tetapi tidak pernah pada hari yang sama.
    ($this->tulis)($kiri, $kanan, '2027-03-01');
    ($this->tulis)($bawah, $kanan, '2027-04-01');
    ($this->tulis)($kiri, $bawah, '2027-05-01');

    expect(array_map(melingkarSejak(...), [$puncak, $kiri, $kanan, $bawah, $baru]))->toBe(array_fill(0, 5, null));
});

it('menemukan lingkaran berapa pun orangnya, mulai hari mata rantai terakhirnya berlaku', function (int $jumlah) {
    $orang = ($this->orang)($jumlah);
    foreach ($orang as $urutan => $id) {
        // Orang pertama paling akhir punya atasan, yaitu orang terakhir.
        ($this->tulis)($id, $orang[$urutan - 1] ?? $orang[$jumlah - 1], $urutan === 0 ? '2028-02-29' : "2027-0{$urutan}-01");
    }

    expect(array_map(melingkarSejak(...), $orang))->toBe(array_fill(0, $jumlah, '2028-02-29'));
})->with([2, 3, 6]);

it('membedakan sehari yang tumpang tindih dari yang tepat bersambung', function (string $mulai, ?string $harapan) {
    [$satu, $dua] = ($this->orang)(2);
    ($this->tulis)($satu, $dua);
    ($this->tulis)($satu, null, '2027-04-01');
    ($this->tulis)($dua, $satu, $mulai);

    expect([melingkarSejak($satu), melingkarSejak($dua)])->toBe([$harapan, $harapan]);
})->with([['2027-04-01', null], ['2027-03-31', '2027-03-31'], ['2027-01-01', '2027-01-01']]);

it('menerima tiga mata rantai yang saling tumpang tindih tetapi tidak pernah bertiga', function () {
    [$satu, $dua, $tiga] = ($this->orang)(3);
    ($this->tulis)($satu, $dua);
    ($this->tulis)($satu, null, '2027-04-01');
    ($this->tulis)($dua, $tiga, '2027-03-01');
    ($this->tulis)($tiga, $satu);
    ($this->tulis)($tiga, null, '2027-02-01');
    ($this->tulis)($tiga, $satu, '2027-04-01');

    expect(array_map(melingkarSejak(...), [$satu, $dua, $tiga]))->toBe([null, null, null]);
});

it('berhenti di orang yang keluar atau batal bergabung, sampai ia masuk lagi', function (string $berhenti) {
    [$satu, $dua, $tiga] = ($this->orang)(3);
    ($this->tulis)($dua, $tiga);
    ($this->tulis)($dua, null, '2027-03-01', $berhenti);
    ($this->tulis)($satu, $dua, '2027-03-01');
    ($this->tulis)($tiga, $satu, '2027-03-01');
    expect(array_map(melingkarSejak(...), [$satu, $dua, $tiga]))->toBe([null, null, null]);

    ($this->tulis)($dua, $tiga, '2027-06-01');
    expect(array_map(melingkarSejak(...), [$satu, $dua, $tiga]))->toBe(['2027-06-01', '2027-06-01', '2027-06-01']);
})->with(['exited', 'did_not_join']);

it('tidak membaca baris yang dibatalkan, dan menemukan lingkaran dari baris lama yang diperpanjang pembatalan', function () {
    [$satu, $dua] = ($this->orang)(2);
    ($this->tulis)($satu, $dua);
    $lepas = ($this->tulis)($satu, null, '2027-03-01');
    ($this->tulis)($dua, $satu, '2027-02-01', batal: true);
    ($this->tulis)($dua, $satu, '2027-05-01');
    expect(melingkarSejak($satu))->toBeNull();

    ($this->batalkan)($lepas);
    expect([melingkarSejak($satu), melingkarSejak($dua)])->toBe(['2027-05-01', '2027-05-01']);
});

it('menyebut tanggal paling awal bila lingkarannya lebih dari satu, bukan yang jaraknya paling dekat', function () {
    [$satu, $dua, $tiga, $empat] = ($this->orang)(4);
    // Lewat empat dan tiga selama Februari, lalu lewat dua sejak Juni.
    ($this->tulis)($satu, $empat);
    ($this->tulis)($satu, $dua, '2027-03-01');
    ($this->tulis)($empat, $tiga);
    ($this->tulis)($tiga, $satu, '2027-02-01');
    ($this->tulis)($dua, $satu, '2027-06-01');

    expect(array_map(melingkarSejak(...), [$satu, $dua, $tiga, $empat]))->toBe(['2027-02-01', '2027-06-01', '2027-02-01', '2027-02-01']);
});

it('tetap berhenti dan menerima bila lingkarannya tidak melewati karyawan itu', function () {
    [$satu, $dua, $tiga, $empat] = ($this->orang)(4);
    ($this->tulis)($satu, $dua);
    ($this->tulis)($dua, $tiga);
    ($this->tulis)($tiga, $empat);
    ($this->tulis)($empat, $dua);
    // Penempatan yang berganti di dalam lingkaran memecah masa berlakunya.
    ($this->tulis)($tiga, $empat, '2027-02-01');
    ($this->tulis)($empat, $dua, '2027-03-01');

    expect(array_map(melingkarSejak(...), [$satu, $dua]))->toBe([null, '2027-01-01']);
});

it('memakai satu query, berapa pun jenjang dan penempatannya', function () {
    $orang = ($this->orang)(30);
    foreach ($orang as $urutan => $id) {
        ($this->tulis)($id, $orang[$urutan - 1] ?? null);
        ($this->tulis)($id, $orang[$urutan - 1] ?? null, '2027-02-01');
    }
    DB::enableQueryLog();

    expect(melingkarSejak($orang[29]))->toBeNull()
        ->and(DB::getQueryLog())->toHaveCount(1);
});

it('sama dengan hitungan per hari pada ratusan perubahan, koreksi, dan pembatalan acak', function () {
    $orang = ($this->orang)(8);
    $benih = random_int(1, PHP_INT_MAX);
    $acak = new Randomizer(new Mt19937($benih));
    $pilih = fn (array $isi) => $isi[$acak->getInt(0, count($isi) - 1)];
    $hari = array_map(fn (int $hari): string => sprintf('2027-01-%02d', $hari), range(1, 20));
    $hasil = ['diterima' => 0, 'ditolak' => 0];

    for ($i = 0; $i < 600; $i++) {
        [$siapa, $tanggal, $undian] = [$pilih($orang), $pilih($hari), $acak->getInt(1, 100)];
        $lama = DB::table('employee_assignments')->where(['employee_id' => $siapa, 'effective_from' => $tanggal])->whereNull('voided_at')->value('id');
        DB::beginTransaction();
        $lama === null || ($this->batalkan)($lama);

        // Tanpa pengganti, barisnya hanya dibatalkan.
        if ($undian > 30 || $lama === null) {
            ($this->tulis)($siapa, $pilih([null, ...array_values(array_diff($orang, [$siapa]))]), $tanggal, $undian > 90 ? 'exited' : 'active');
        }

        $harapan = AlatUjiPenempatan::hariMelingkar($siapa, $hari);
        expect(melingkarSejak($siapa))->toBe($harapan, "benih {$benih}, perubahan {$i}");
        // Yang ditolak dibatalkan seperti di Action, jadi datanya tidak pernah melingkar.
        $harapan === null ? DB::commit() : DB::rollBack();
        $hasil[$harapan === null ? 'diterima' : 'ditolak']++;
    }

    expect(array_filter($orang, fn (int $satu): bool => AlatUjiPenempatan::hariMelingkar($satu, $hari) !== null))->toBe([], "benih {$benih}")
        // Tanpa ini, data acak yang kebetulan tidak pernah atau selalu melingkar terlihat lulus.
        ->and($hasil['diterima'])->toBeGreaterThan(100, "benih {$benih}")
        ->and($hasil['ditolak'])->toBeGreaterThan(20, "benih {$benih}");
});
