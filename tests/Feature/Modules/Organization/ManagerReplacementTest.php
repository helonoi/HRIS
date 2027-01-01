<?php

use App\Models\User;
use App\Modules\Organization\Actions\ExitEmployee;
use App\Modules\Organization\Actions\RejoinEmployee;
use App\Modules\Organization\Actions\VoidEmployeeAssignment;
use App\Modules\Organization\Contracts\EmployeeAssignments;
use App\Modules\Organization\Enums\ManagerOption;
use App\Modules\Organization\Models\Employee;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;

/*
 * Pengganti persetujuan saat atasan keluar, dan daftar karyawan yang perlu atasan baru. Kecuali ditulis lain, semua orang
 * aktif sejak 1 Januari 2026.
 */

function penyetuju(Employee|int $orang, string $tanggal): ?int
{
    return app(EmployeeAssignments::class)->approverFor($orang instanceof Employee ? $orang->id : $orang, new DateTimeImmutable($tanggal));
}

/** @return array<int, string> Id karyawan => hari pertama tanpa atasan, dalam urutan aslinya. */
function perluAtasan(string $hariIni): array
{
    return array_map(fn (DateTimeImmutable $sejak): string => $sejak->format('Y-m-d H:i e'), app(EmployeeAssignments::class)->needingNewManager(new DateTimeImmutable($hariIni)));
}

/**
 * Hitungan pembanding di PHP, satu hari demi satu hari.
 *
 * @param  list<array<string, mixed>>  $baris
 * @return array<int, array{bekerja: bool, atasan: int|null}> Keadaan setiap orang pada hari itu. Yang keluar tetap membawa atasan terakhirnya.
 */
function keadaan(array $baris, string $hari): array
{
    $keadaan = [];
    foreach (collect($baris)->whereNull('voided_at')->where('effective_from', '<=', $hari)->sortBy('effective_from') as $satu) {
        $bekerja = in_array($satu['status'], ['onboarding', 'active'], true);
        $keadaan[$satu['employee_id']] = ['bekerja' => $bekerja, 'atasan' => $bekerja ? $satu['manager_id'] : $keadaan[$satu['employee_id']]['atasan'] ?? null];
    }

    return $keadaan;
}

function penyetujuPembanding(array $keadaan, int $orang): ?int
{
    $bekerja = fn (?int $id): bool => $keadaan[$id]['bekerja'] ?? false;
    $naik = function (?int $id, Closure $lanjut) use ($keadaan): ?int {
        for ($dilewati = []; $id !== null && $lanjut($id) && ! isset($dilewati[$id]); $id = $keadaan[$id]['atasan'] ?? null) {
            $dilewati[$id] = true;
        }

        return $id;
    };
    $pengganti = $bekerja($orang) ? $naik($keadaan[$orang]['atasan'], fn (int $id): bool => ! $bekerja($id)) : null;

    // Orang itu sendiri atau bawahannya: rantai di atas penggantinya, selama semuanya bekerja, sampai ke orang itu.
    return ! $bekerja($pengganti) || $naik($pengganti, fn (int $id): bool => $id !== $orang && $bekerja($id)) === $orang ? null : $pengganti;
}

beforeEach(function () {
    // Penelusuran yang tidak pernah berhenti menjadi tes yang gagal, bukan tes yang menggantung.
    DB::statement("set local statement_timeout = '10s'");
    $this->unit = AlatUjiPenempatan::unit();
    $this->pencatat = User::factory()->createQuietly();
    $this->orang = function (?Employee $atasan = null, string $tanggal = '2026-01-01', array $isi = []): Employee {
        $orang = Employee::factory()->create();
        AlatUjiPenempatan::tulis($orang, $tanggal, $this->unit, ['manager_id' => $atasan?->id, ...$isi]);

        return $orang;
    };
    $this->keluar = fn (Employee $orang, string $hariTerakhir) => app(ExitEmployee::class)->handle($orang, new DateTimeImmutable($hariTerakhir), $this->pencatat);
    $this->masukLagi = fn (Employee $orang, string $tanggal) => app(RejoinEmployee::class)
        ->handle($orang, new DateTimeImmutable($tanggal), ...$this->unit, recorder: $this->pencatat, manager: ManagerOption::None);
});

it('memilih atasan langsung sampai hari terakhirnya, lalu naik setingkat demi setingkat, lalu HR', function () {
    $puncak = ($this->orang)();
    $direktur = ($this->orang)($puncak);
    $manajer = ($this->orang)($direktur, isi: ['status' => 'onboarding']);
    $staf = ($this->orang)($manajer);
    ($this->keluar)($manajer, '2026-03-31');
    ($this->keluar)($direktur, '2026-04-30');
    ($this->keluar)($puncak, '2026-05-31');

    expect(array_map(fn (string $hari): ?int => penyetuju($staf, $hari), ['2026-03-31', '2026-04-01', '2026-04-30', '2026-05-01', '2026-05-31', '2026-06-01']))
        ->toBe([$manajer->id, $direktur->id, $direktur->id, $puncak->id, $puncak->id, null]);

    ($this->masukLagi)($direktur, '2026-07-01');
    expect([penyetuju($staf, '2026-06-30'), penyetuju($staf, '2026-07-01')])->toBe([null, $direktur->id]);
});

it('naik lewat penempatan terakhir atasannya, bukan yang sebelumnya atau yang dibatalkan', function () {
    [$lama, $baru, $lain] = [($this->orang)(), ($this->orang)(), ($this->orang)()];
    $manajer = ($this->orang)($lama);
    $staf = ($this->orang)($manajer);
    AlatUjiPenempatan::gantiAtasan($manajer, $baru, '2026-02-01');
    AlatUjiPenempatan::tulis($manajer, '2026-03-01', $this->unit, ['manager_id' => $lain->id, 'voided_at' => now()]);
    ($this->keluar)($manajer, '2026-03-31');

    expect(penyetuju($staf, '2026-04-01'))->toBe($baru->id);
});

it('mengalihkan ke HR bila tidak ada yang bisa memutuskan', function () {
    $puncak = ($this->orang)();
    $staf = ($this->orang)($puncak);
    ($this->keluar)($staf, '2026-03-31');
    // Atasan yang mundur sebelum hari pertamanya tidak punya penempatan yang berlaku.
    $mundur = Employee::factory()->create();
    AlatUjiPenempatan::tulis($mundur, '2026-01-01', $this->unit, ['manager_id' => $puncak->id, 'status' => 'onboarding', 'voided_at' => now()]);
    EmployeeAssignment::factory()->didNotJoin()->create(['employee_id' => $mundur, 'effective_from' => '2026-01-01']);
    $bawahanMundur = ($this->orang)($mundur);

    expect(penyetuju($puncak, '2026-01-01'))->toBeNull()
        ->and([penyetuju($staf, '2026-03-31'), penyetuju($staf, '2026-04-01'), penyetuju($staf, '2025-12-31')])->toBe([$puncak->id, null, null])
        ->and(penyetuju($bawahanMundur, '2026-01-01'))->toBeNull()
        ->and(perluAtasan('2026-01-01'))->toBe([$bawahanMundur->id => '2026-01-01 00:00 UTC']);
});

it('tidak pernah menunjuk dirinya sendiri atau bawahannya sebagai pengganti', function () {
    $direktur = ($this->orang)();
    $manajer = ($this->orang)($direktur);
    $staf = ($this->orang)($manajer);
    ($this->keluar)($manajer, '2026-01-31');
    expect(penyetuju($staf, '2026-02-01'))->toBe($direktur->id);

    // Direkturnya pindah ke bawah seseorang yang menjadi bawahan staf itu, lalu orang di tengahnya keluar.
    $tengah = ($this->orang)($staf);
    AlatUjiPenempatan::gantiAtasan($direktur, $tengah, '2026-03-01');
    expect([penyetuju($staf, '2026-02-28'), penyetuju($staf, '2026-03-01')])->toBe([$direktur->id, null])
        ->and(penyetuju($direktur, '2026-03-01'))->toBe($tengah->id);

    // Direkturnya ikut keluar, sehingga rantainya berujung di staf itu sendiri.
    ($this->keluar)($tengah, '2026-04-30');
    ($this->keluar)($direktur, '2026-04-30');
    expect(penyetuju($staf, '2026-05-01'))->toBeNull();
});

it('tetap berhenti bila datanya melingkar', function () {
    [$satu, $dua] = [Employee::factory()->create(), Employee::factory()->create()];
    AlatUjiPenempatan::tulis($satu, '2026-01-01', $this->unit, ['manager_id' => $dua->id]);
    AlatUjiPenempatan::tulis($dua, '2026-01-01', $this->unit, ['manager_id' => $satu->id]);
    $staf = ($this->orang)($satu);
    expect(penyetuju($staf, '2026-01-01'))->toBe($satu->id);

    ($this->keluar)($satu, '2026-01-31');
    ($this->keluar)($dua, '2026-01-31');
    expect(penyetuju($staf, '2026-02-01'))->toBeNull();
});

it('menolak karyawan yang tidak ada dan tanggal yang membawa jam', function () {
    expect(fn () => penyetuju(0, '2026-01-01'))->toThrow(InvalidArgumentException::class, 'Karyawan tidak ada: 0')
        ->and(fn () => penyetuju(0, '2026-01-01 07:00'))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam')
        ->and(fn () => perluAtasan('2026-01-01 07:00'))->toThrow(InvalidArgumentException::class, 'tidak boleh membawa jam');
});

it('memuat bawahan sejak tanggal keluar atasannya dicatat, sampai tanggal itu dibatalkan', function () {
    $puncak = ($this->orang)();
    [$satu, $dua] = [($this->orang)($puncak), ($this->orang)($puncak)];
    $staf = [($this->orang)($satu), ($this->orang)($dua), ($this->orang)($dua)];
    expect(perluAtasan('2026-03-10'))->toBe([]);

    ($this->keluar)($satu, '2026-04-30');
    ($this->keluar)($dua, '2026-04-15');
    // Dari yang paling awal kosong. Pimpinan puncak yang memang tanpa atasan tidak ikut.
    expect(perluAtasan('2026-03-10'))->toBe([
        $staf[1]->id => '2026-04-16 00:00 UTC', $staf[2]->id => '2026-04-16 00:00 UTC', $staf[0]->id => '2026-05-01 00:00 UTC',
    ])->and(perluAtasan('2030-01-01'))->toBe(perluAtasan('2026-03-10'));

    foreach ([$satu, $dua] as $atasan) {
        app(VoidEmployeeAssignment::class)->handle(AlatUjiPenempatan::berlaku($atasan)->get()->last());
    }
    expect(perluAtasan('2026-03-10'))->toBe([]);
});

it('menghapus karyawan dari daftar begitu atasan barunya berlaku mulai hari kosong itu', function (string $mulai, bool $masihKosong) {
    [$lama, $baru] = [($this->orang)(), ($this->orang)()];
    $staf = [($this->orang)($lama), ($this->orang)($lama)];
    ($this->keluar)($lama, '2026-03-31');
    AlatUjiPenempatan::gantiAtasan($staf[0], $baru, $mulai);
    AlatUjiPenempatan::gantiAtasan($staf[1], ManagerOption::None, $mulai);
    $kosong = fn (bool $ada): array => $ada ? array_fill_keys([$staf[0]->id, $staf[1]->id], '2026-04-01 00:00 UTC') : [];

    expect(perluAtasan('2026-03-10'))->toBe($kosong($masihKosong))
        ->and(perluAtasan('2026-04-14'))->toBe($kosong($masihKosong))
        // Masa kosong yang sudah berakhir tidak perlu diisi lagi.
        ->and(perluAtasan('2026-04-15'))->toBe([]);
})->with(['sebelumnya' => ['2026-03-15', false], 'tepat di hari itu' => ['2026-04-01', false], 'terlambat' => ['2026-04-15', true]]);

it('tidak menggeser hari pertama kosongnya karena perubahan lain sesudahnya', function () {
    $atasan = ($this->orang)();
    $staf = ($this->orang)($atasan);
    ($this->keluar)($atasan, '2026-03-31');
    // Pindah unit tanpa menyentuh atasannya, jadi atasan yang sudah keluar ikut disalin.
    AlatUjiPenempatan::simpan($staf, '2026-05-01', AlatUjiPenempatan::unit());

    expect(perluAtasan('2026-06-01'))->toBe([$staf->id => '2026-04-01 00:00 UTC']);
});

it('hanya menghitung hari-hari karyawannya sendiri bekerja, sampai atasannya masuk lagi', function () {
    $atasan = ($this->orang)();
    [$bertahan, $lebihDulu, $menyusul] = [($this->orang)($atasan), ($this->orang)($atasan), ($this->orang)($atasan)];
    ($this->keluar)($lebihDulu, '2026-03-31');
    ($this->keluar)($atasan, '2026-03-31');
    ($this->keluar)($menyusul, '2026-04-30');
    ($this->masukLagi)($atasan, '2026-06-01');
    $kosong = '2026-04-01 00:00 UTC';

    expect(perluAtasan('2026-04-30'))->toBe([$bertahan->id => $kosong, $menyusul->id => $kosong])
        ->and(perluAtasan('2026-05-01'))->toBe([$bertahan->id => $kosong])
        ->and(perluAtasan('2026-06-01'))->toBe([]);
});

it('sama dengan hitungan per hari di PHP pada riwayat acak, dengan satu query setiap kali', function () {
    $orang = Employee::factory()->count(20)->create()->modelKeys();
    $benih = random_int(1, PHP_INT_MAX);
    $acak = new Randomizer(new Mt19937($benih));
    $pilih = fn (array $isi) => $isi[$acak->getInt(0, count($isi) - 1)];
    $hari = array_map(fn (int $hari): string => sprintf('2026-01-%02d', $hari), range(1, 14));
    [$dasar, $kosong] = [EmployeeAssignment::factory()->raw(), EmployeeAssignment::factory()->exited()->raw()];

    // Diulang sampai cukup banyak yang naik ke pengganti dan ke HR. Tanpa itu, data yang kebetulan mudah terlihat lulus.
    do {
        [$baris, $harapan, $jumlah] = [[], [], ['pengganti' => 0, 'HR' => 0]];

        foreach ($orang as $id) {
            // Tiga hari pertama dan terakhir tanpa perubahan, supaya keadaan sebelum dan sesudahnya ikut diperiksa.
            foreach (array_slice($hari, 3, 8) as $tanggal) {
                foreach ([[35, false], [10, true]] as [$persen, $batal]) {
                    if ($acak->getInt(1, 100) <= $persen) {
                        $status = $pilih(['active', 'active', 'active', 'onboarding', 'exited', 'exited', 'did_not_join']);
                        $baris[] = [
                            ...(in_array($status, ['exited', 'did_not_join'], true) ? $kosong : [...$dasar, 'manager_id' => $pilih([null, ...array_diff($orang, [$id])])]),
                            'employee_id' => $id, 'effective_from' => $tanggal, 'status' => $status, 'voided_at' => $batal ? now() : null, 'created_at' => now(),
                        ];
                    }
                }
            }
        }

        $keadaan = array_combine($hari, array_map(fn (string $satu): array => keadaan($baris, $satu), $hari));
        $tanpaAtasan = fn (int $id, string $satu): bool => ($keadaan[$satu][$id]['bekerja'] ?? false)
            && $keadaan[$satu][$id]['atasan'] !== null && ! ($keadaan[$satu][$keadaan[$satu][$id]['atasan']]['bekerja'] ?? false);

        foreach ($hari as $satu) {
            foreach ($orang as $id) {
                $harapan[$satu][$id] = penyetujuPembanding($keadaan[$satu], $id);
                $jumlah[$harapan[$satu][$id] === null ? 'HR' : 'pengganti'] += (int) $tanpaAtasan($id, $satu);
            }
        }
    } while (min($jumlah) < 10);

    foreach ($baris as $satu) {
        DB::table('employee_assignments')->insert($satu);
    }
    DB::enableQueryLog();

    foreach ($hari as $urutan => $satu) {
        $daftar = [];
        foreach ($orang as $id) {
            expect(penyetuju($id, $satu))->toBe($harapan[$satu][$id], "benih {$benih}, karyawan {$id}, {$satu}");

            // Hari kosong pertama yang belum lewat, lalu mundur ke awal masa kosongnya.
            $awal = array_find_key($hari, fn (string $lain, int $ke): bool => $ke >= $urutan && $tanpaAtasan($id, $lain));
            while ($awal > 0 && $tanpaAtasan($id, $hari[$awal - 1])) {
                $awal--;
            }
            $awal === null || $daftar[$id] = "{$hari[$awal]} 00:00 UTC";
        }
        asort($daftar);
        expect(perluAtasan($satu))->toBe($daftar, "benih {$benih}, {$satu}");
    }

    expect(DB::getQueryLog())->toHaveCount(count($hari) * (count($orang) + 1));
});
