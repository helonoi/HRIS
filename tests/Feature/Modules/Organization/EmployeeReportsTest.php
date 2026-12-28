<?php

use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** [bawahan langsung, semua bawahan] pada satu tanggal. */
function bawahan(int $atasan, string $tanggal): array
{
    [$layanan, $hari] = [app(EmployeeAssignments::class), new DateTimeImmutable($tanggal)];

    return [$layanan->directReportIds($atasan, $hari), $layanan->allReportIds($atasan, $hari)];
}

/** Hitungan pembanding di PHP: baris yang berlaku untuk tiap orang, lalu atasannya ditelusuri satu per satu. */
function bawahanPembanding(array $baris, int $atasan, string $tanggal): array
{
    $berlaku = [];
    foreach ($baris as $satu) {
        $lama = $berlaku[$satu['employee_id']]['effective_from'] ?? '';
        if ($satu['voided_at'] === null && $satu['effective_from'] <= $tanggal && $satu['effective_from'] > $lama) {
            $berlaku[$satu['employee_id']] = $satu;
        }
    }
    $bekerja = array_filter($berlaku, fn (array $satu): bool => in_array($satu['status'], ['onboarding', 'active'], true));
    $langsung = fn (int $id): array => isset($bekerja[$id]) ? array_keys(array_filter($bekerja, fn (array $satu): bool => $satu['manager_id'] === $id)) : [];
    $semua = [];
    for ($antrean = $langsung($atasan); $antrean !== [];) {
        $id = array_shift($antrean);
        if ($id !== $atasan && ! in_array($id, $semua, true)) {
            $semua[] = $id;
            array_push($antrean, ...$langsung($id));
        }
    }
    $satuJenjang = $langsung($atasan);
    sort($satuJenjang);
    sort($semua);

    return [$satuJenjang, $semua];
}

beforeEach(function () {
    // Penelusuran yang tidak pernah berhenti menjadi tes yang gagal, bukan tes yang menggantung.
    DB::statement("set local statement_timeout = '10s'");
    $this->dasar = EmployeeAssignment::factory()->raw();
    $this->kosong = EmployeeAssignment::factory()->exited()->raw();
    $this->orang = fn (int $jumlah): array => Employee::factory()->count($jumlah)->create()->modelKeys();
    // Semua orang memakai unit yang sama, karena yang diuji di sini hanya atasannya.
    $this->baris = fn (int $siapa, ?int $atasan, string $tanggal = '2027-01-01', string $status = 'active', bool $batal = false): array => [
        ...(in_array($status, ['exited', 'did_not_join'], true) ? $this->kosong : [...$this->dasar, 'manager_id' => $atasan]),
        'employee_id' => $siapa, 'effective_from' => $tanggal, 'status' => $status, 'voided_at' => $batal ? now() : null, 'created_at' => now(),
    ];
    $this->simpan = fn (mixed ...$isi) => DB::table('employee_assignments')->insert(($this->baris)(...$isi));
});

it('membaca bawahan sehari sebelum, tepat di hari, dan sehari sesudah pergantian atasan', function () {
    [$satu, $dua, $a, $b, $c] = ($this->orang)(5);
    // Disimpan terbalik, supaya urutan hasilnya bukan kebetulan.
    ($this->simpan)($b, $satu, status: 'onboarding');
    ($this->simpan)($a, $satu);
    ($this->simpan)($c, $a);
    ($this->simpan)($a, $dua, '2027-06-01');
    ($this->simpan)($satu, null);
    ($this->simpan)($dua, null);

    expect(bawahan($satu, '2026-12-31'))->toBe([[], []])
        ->and(bawahan($satu, '2027-01-01'))->toBe([[$a, $b], [$a, $b, $c]])
        ->and(bawahan($satu, '2027-05-31'))->toBe([[$a, $b], [$a, $b, $c]])
        ->and(bawahan($satu, '2027-06-01'))->toBe([[$b], [$b]])
        ->and(bawahan($dua, '2027-05-31'))->toBe([[], []])
        ->and(bawahan($dua, '2027-06-01'))->toBe([[$a], [$a, $c]])
        ->and(bawahan($dua, '2027-06-02'))->toBe([[$a], [$a, $c]]);
});

it('tidak membaca baris yang dibatalkan', function () {
    [$satu, $dua, $a] = ($this->orang)(3);
    ($this->simpan)($satu, null);
    ($this->simpan)($dua, null);
    ($this->simpan)($a, $satu);
    ($this->simpan)($a, $dua, '2027-02-01', batal: true);
    ($this->simpan)($a, null, '2027-02-01', 'exited', batal: true);
    ($this->simpan)($satu, null, '2027-02-01', 'exited', batal: true);

    expect(bawahan($satu, '2027-03-01'))->toBe([[$a], [$a]])
        ->and(bawahan($dua, '2027-03-01'))->toBe([[], []]);
});

it('berhenti di orang yang keluar atau batal bergabung, juga bila ia atasan yang ditanyakan', function (string $berhenti) {
    [$atas, $tengah, $bawah] = ($this->orang)(3);
    ($this->simpan)($atas, null);
    ($this->simpan)($tengah, $atas);
    ($this->simpan)($bawah, $tengah);
    ($this->simpan)($tengah, null, '2027-03-01', $berhenti);

    expect(bawahan($atas, '2027-02-28'))->toBe([[$tengah], [$tengah, $bawah]])
        ->and(bawahan($tengah, '2027-02-28'))->toBe([[$bawah], [$bawah]])
        ->and(bawahan($atas, '2027-03-01'))->toBe([[], []])
        ->and(bawahan($tengah, '2027-03-01'))->toBe([[], []]);
})->with(['exited', 'did_not_join']);

it('menghasilkan daftar kosong untuk id yang tidak ada, dan menolak tanggal yang membawa jam', function () {
    $jam = new DateTimeImmutable('2027-01-01 07:00');

    expect(bawahan(0, '2027-01-01'))->toBe([[], []])
        ->and(fn () => app(EmployeeAssignments::class)->directReportIds(0, $jam))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam')
        ->and(fn () => app(EmployeeAssignments::class)->allReportIds(0, $jam))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam');
});

it('tetap berhenti bila datanya melingkar, tanpa memuat orang yang ditanyakan', function () {
    [$a, $b, $c, $d] = ($this->orang)(4);
    ($this->simpan)($a, $c);
    ($this->simpan)($b, $a);
    ($this->simpan)($c, $b);
    ($this->simpan)($d, $c);

    expect(bawahan($a, '2027-01-01'))->toBe([[$b], [$b, $c, $d]])
        ->and(bawahan($c, '2027-01-01'))->toBe([[$a, $d], [$a, $b, $d]])
        ->and(bawahan($d, '2027-01-01'))->toBe([[], []]);
});

it('memakai satu query, berapa pun orang dan jenjangnya', function () {
    $orang = ($this->orang)(30);
    foreach ($orang as $urutan => $id) {
        ($this->simpan)($id, $orang[$urutan - 1] ?? null);
    }
    DB::enableQueryLog();

    expect(bawahan($orang[0], '2027-01-01'))->toBe([[$orang[1]], array_slice($orang, 1)])
        ->and(DB::getQueryLog())->toHaveCount(2);
});

it('sama dengan hitungan sederhana di PHP pada riwayat acak', function () {
    $orang = ($this->orang)(25);
    $benih = random_int(1, PHP_INT_MAX);
    $acak = new Randomizer(new Mt19937($benih));
    $pilih = fn (array $isi) => $isi[$acak->getInt(0, count($isi) - 1)];
    $tanggal = array_map(fn (int $hari): string => sprintf('2027-01-%02d', $hari), range(1, 12));
    $diperiksa = ['2026-12-31', ...$tanggal, '2027-02-01'];

    // Diulang sampai ada cukup jenjang kedua. Tanpa itu, data acak yang kebetulan datar terlihat lulus.
    do {
        [$baris, $harapan, $bertingkat] = [[], [], 0];

        foreach ($orang as $id) {
            foreach ($tanggal as $hari) {
                // Baris batal boleh setanggal dengan baris yang berlaku.
                foreach ([[25, false], [10, true]] as [$persen, $batal]) {
                    if ($acak->getInt(1, 100) <= $persen) {
                        $baris[] = ($this->baris)($id, $pilih([null, ...array_diff($orang, [$id])]), $hari,
                            $pilih(['active', 'active', 'active', 'active', 'onboarding', 'exited', 'did_not_join']), $batal);
                    }
                }
            }
        }
        foreach ($diperiksa as $hari) {
            foreach ($orang as $id) {
                $harapan[$hari][$id] = bawahanPembanding($baris, $id, $hari);
                $bertingkat += (int) ($harapan[$hari][$id][0] !== $harapan[$hari][$id][1]);
            }
        }
    } while ($bertingkat <= 10);

    foreach ($baris as $satu) {
        DB::table('employee_assignments')->insert($satu);
    }
    foreach ($diperiksa as $hari) {
        foreach ($orang as $id) {
            expect(bawahan($id, $hari))->toBe($harapan[$hari][$id], "benih {$benih}, karyawan {$id}, {$hari}");
        }
    }
});
