<?php

// Sengaja tanpa strict_types: PHP di mode ini mengubah float jadi int atau string diam-diam untuk
// parameter bertipe int atau string, jadi tes di sini membuktikan Rupiah tetap menolaknya.
// Semua persen, faktor, pecahan, dan kelipatan di file ini angka fiktif, bukan nilai regulasi.

use App\Modules\Core\Enums\RoundingRule;
use App\Modules\Core\ValueObjects\Rupiah;

describe('pembuatan', function () {
    it('menerima int dan string angka bulat', function (int|string $masukan, int $hasil) {
        expect(Rupiah::of($masukan)->toInt())->toBe($hasil);
    })->with([
        [7_500_000, 7_500_000],
        [0, 0],
        [-2_500, -2_500],
        ['7500000', 7_500_000],
        ['-2500', -2_500],
        ['-0', 0],
        [PHP_INT_MAX, PHP_INT_MAX],
        [PHP_INT_MIN, PHP_INT_MIN],
        [(string) PHP_INT_MAX, PHP_INT_MAX],
        [(string) PHP_INT_MIN, PHP_INT_MIN],
    ]);

    it('menolak selain bilangan bulat', function (mixed $masukan) {
        expect(fn () => Rupiah::of($masukan))->toThrow(InvalidArgumentException::class);
    })->with([
        'desimal' => ['7500000.50'],
        'desimal nol' => ['7500000.0'],
        'pemisah ribuan titik' => ['7.500.000'],
        'satu pemisah ribuan' => ['7.500'],
        'pemisah ribuan koma' => ['7,500,000'],
        'teks' => ['tujuh juta'],
        'berawalan Rp' => ['Rp7500000'],
        'kosong' => [''],
        'minus saja' => ['-'],
        'spasi' => [' 7500000'],
        'baris baru' => ["7500000\n"],
        'eksponen' => ['75e5'],
        'pecahan' => ['10/2'],
        'heksadesimal' => ['0x1A'],
        'null' => [null],
        'bool' => [true],
        'float pecahan' => [7500000.5],
        'float bulat' => [7500000.0],
    ]);

    it('menolak string di luar batas bigint', function (string $masukan) {
        expect(fn () => Rupiah::of($masukan))->toThrow(OverflowException::class);
    })->with(['9223372036854775808', '-9223372036854775809']);
});

describe('operasi bulat', function () {
    it('menghitung tanpa mengubah objek asal', function () {
        $a = Rupiah::of(10_000);
        $b = Rupiah::of(-2_500);

        expect($a->plus($b)->toInt())->toBe(7_500)
            ->and($a->minus($b)->toInt())->toBe(12_500)
            ->and($b->times(3)->toInt())->toBe(-7_500)
            ->and($a->times(0)->toInt())->toBe(0)
            ->and($a->negated()->toInt())->toBe(-10_000)
            ->and($b->negated()->toInt())->toBe(2_500)
            ->and($b->abs()->toInt())->toBe(2_500)
            ->and($a->abs()->toInt())->toBe(10_000)
            ->and($a->toInt())->toBe(10_000)
            ->and($b->toInt())->toBe(-2_500);
    });

    it('membandingkan dan memeriksa tanda', function () {
        expect(Rupiah::of(1)->compareTo(Rupiah::of(2)))->toBe(-1)
            ->and(Rupiah::of(2)->compareTo(Rupiah::of(2)))->toBe(0)
            ->and(Rupiah::of(2)->compareTo(Rupiah::of(-2)))->toBe(1)
            ->and(Rupiah::of(2)->equals(Rupiah::of('2')))->toBeTrue()
            ->and(Rupiah::of(2)->equals(Rupiah::of(-2)))->toBeFalse();

        foreach ([-1, 0, 1] as $nilai) {
            expect(Rupiah::of($nilai)->isNegative())->toBe($nilai === -1)
                ->and(Rupiah::of($nilai)->isZero())->toBe($nilai === 0)
                ->and(Rupiah::of($nilai)->isPositive())->toBe($nilai === 1);
        }
    });

    it('menjumlahkan daftar', function () {
        expect(Rupiah::sum(Rupiah::of(5_000), Rupiah::of(-2_000), Rupiah::of(1))->toInt())->toBe(3_001)
            ->and(Rupiah::sum()->toInt())->toBe(0)
            // Yang diperiksa hasil akhirnya, jadi urutan daftar tidak berpengaruh.
            ->and(Rupiah::sum(Rupiah::of(PHP_INT_MAX), Rupiah::of(1), Rupiah::of(-1))->toInt())->toBe(PHP_INT_MAX);
    });

    it('boleh tepat di batas bigint', function () {
        expect(Rupiah::of(PHP_INT_MAX - 1)->plus(Rupiah::of(1))->toInt())->toBe(PHP_INT_MAX)
            ->and(Rupiah::of(PHP_INT_MIN + 1)->minus(Rupiah::of(1))->toInt())->toBe(PHP_INT_MIN)
            ->and(Rupiah::of(PHP_INT_MAX)->negated()->toInt())->toBe(-PHP_INT_MAX);
    });

    it('melempar exception bila hasil melewati batas bigint', function (Closure $operasi) {
        expect($operasi)->toThrow(OverflowException::class);
    })->with([
        'tambah' => [fn () => Rupiah::of(PHP_INT_MAX)->plus(Rupiah::of(1))],
        'kurang' => [fn () => Rupiah::of(PHP_INT_MIN)->minus(Rupiah::of(1))],
        'kali' => [fn () => Rupiah::of(PHP_INT_MAX)->times(2)],
        'negasi PHP_INT_MIN' => [fn () => Rupiah::of(PHP_INT_MIN)->negated()],
        'nilai mutlak PHP_INT_MIN' => [fn () => Rupiah::of(PHP_INT_MIN)->abs()],
        'jumlah' => [fn () => Rupiah::sum(Rupiah::of(PHP_INT_MAX), Rupiah::of(1))],
        'persen' => [fn () => Rupiah::of(PHP_INT_MAX)->percentage('100.01', RoundingRule::Floor)],
        'faktor' => [fn () => Rupiah::of(PHP_INT_MIN)->multipliedByFactor('1.5', RoundingRule::Floor)],
        'prorata' => [fn () => Rupiah::of(PHP_INT_MAX)->prorate(3, 2, RoundingRule::Floor)],
        'kelipatan' => [fn () => Rupiah::of(PHP_INT_MAX)->roundToMultipleOf(1000, RoundingRule::Ceiling)],
    ]);
});

describe('operasi dengan pecahan', function () {
    // Nilai dalam perseratus: 250 berarti 2,50 sebelum dibulatkan.
    it('membulatkan sesuai aturan', function (int $perseratus, RoundingRule $aturan, int $hasil) {
        $nilai = Rupiah::of($perseratus);

        expect($nilai->percentage('1', $aturan)->toInt())->toBe($hasil)
            ->and($nilai->multipliedByFactor('0.01', $aturan)->toInt())->toBe($hasil)
            ->and($nilai->prorate(1, 100, $aturan)->toInt())->toBe($hasil)
            ->and($nilai->roundToMultipleOf(100, $aturan)->toInt())->toBe($hasil * 100);
    })->with(function () {
        $kasus = [
            // perseratus => [Floor, Ceiling, TowardsZero, HalfAwayFromZero]
            200 => [2, 2, 2, 2],
            249 => [2, 3, 2, 2],
            250 => [2, 3, 2, 3],
            251 => [2, 3, 2, 3],
            50 => [0, 1, 0, 1],
            0 => [0, 0, 0, 0],
            -50 => [-1, 0, 0, -1],
            -200 => [-2, -2, -2, -2],
            -249 => [-3, -2, -2, -2],
            -250 => [-3, -2, -2, -3],
            -251 => [-3, -2, -2, -3],
        ];

        $aturan = [
            RoundingRule::Floor,
            RoundingRule::Ceiling,
            RoundingRule::TowardsZero,
            RoundingRule::HalfAwayFromZero,
        ];

        foreach ($kasus as $perseratus => $hasil) {
            foreach ($aturan as $i => $satuAturan) {
                yield "{$perseratus} {$satuAturan->name}" => [$perseratus, $satuAturan, $hasil[$i]];
            }
        }
    });

    it('mengalikan persen dan faktor desimal', function () {
        $gaji = Rupiah::of(7_500_000);

        expect($gaji->percentage('1.75', RoundingRule::Floor)->toInt())->toBe(131_250)
            ->and($gaji->multipliedByFactor('1.75', RoundingRule::Floor)->toInt())->toBe(13_125_000)
            ->and($gaji->percentage('0', RoundingRule::Ceiling)->isZero())->toBeTrue()
            ->and($gaji->percentage('0.00', RoundingRule::Ceiling)->isZero())->toBeTrue()
            ->and($gaji->multipliedByFactor('0', RoundingRule::Ceiling)->isZero())->toBeTrue()
            ->and($gaji->percentage('-10', RoundingRule::Floor)->toInt())->toBe(-750_000);
    });

    it('menghitung prorata', function () {
        // 7.500.000 x 17 / 22 = 5.795.454,54...
        expect(Rupiah::of(7_500_000)->prorate(17, 22, RoundingRule::Floor)->toInt())->toBe(5_795_454)
            ->and(Rupiah::of(7_500_000)->prorate(17, 22, RoundingRule::HalfAwayFromZero)->toInt())->toBe(5_795_455)
            ->and(Rupiah::of(-7_500_000)->prorate(17, 22, RoundingRule::Floor)->toInt())->toBe(-5_795_455)
            ->and(Rupiah::of(7_500_000)->prorate(22, 22, RoundingRule::Floor)->toInt())->toBe(7_500_000)
            ->and(Rupiah::of(7_500_000)->prorate(0, 22, RoundingRule::Ceiling)->toInt())->toBe(0);
    });

    it('membulatkan sekali saja, di akhir', function () {
        // 99 x 0,5% = 0,495. Bila dibulatkan dulu ke 0,50, hasilnya keliru jadi 1.
        expect(Rupiah::of(99)->percentage('0.5', RoundingRule::HalfAwayFromZero)->toInt())->toBe(0)
            // 1/3 tidak punya bentuk desimal yang pas; bila dibagi dulu, 3 x 0,333... jadi 0.
            ->and(Rupiah::of(3)->prorate(1, 3, RoundingRule::Floor)->toInt())->toBe(1)
            // Hasil antara boleh melewati bigint selama hasil akhirnya muat.
            ->and(Rupiah::of(PHP_INT_MAX)->prorate(PHP_INT_MAX, PHP_INT_MAX, RoundingRule::Floor)->toInt())->toBe(PHP_INT_MAX)
            // Presisi penuh: float hanya teliti sampai 2^53.
            ->and(Rupiah::of(PHP_INT_MAX)->percentage('100', RoundingRule::Floor)->toInt())->toBe(PHP_INT_MAX);
    });

    it('menolak penyebut dan kelipatan nol atau negatif', function (int $nilai) {
        expect(fn () => Rupiah::of(1_000)->prorate(1, $nilai, RoundingRule::Floor))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Rupiah::of(1_000)->roundToMultipleOf($nilai, RoundingRule::Floor))->toThrow(InvalidArgumentException::class);
    })->with([0, -1, -1000]);

    it('menolak persen dan faktor yang bukan string desimal', function (mixed $masukan) {
        expect(fn () => Rupiah::of(1_000)->percentage($masukan, RoundingRule::Floor))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Rupiah::of(1_000)->multipliedByFactor($masukan, RoundingRule::Floor))->toThrow(InvalidArgumentException::class);
    })->with([1.75, 2.0, 2, '1,75', '1.75%', '1.', '.5', '1e3', '1/3', '', 'abc', "1.75\n"]);
});

describe('penjagaan', function () {
    it('menolak float di setiap parameter bilangan bulat', function (float $nilai) {
        expect(fn () => Rupiah::of(1_000)->times($nilai))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Rupiah::of(1_000)->prorate($nilai, 22, RoundingRule::Floor))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Rupiah::of(1_000)->prorate(1, $nilai, RoundingRule::Floor))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Rupiah::of(1_000)->roundToMultipleOf($nilai, RoundingRule::Floor))->toThrow(InvalidArgumentException::class);
    })->with([2.0, 2.5]);

    it('tidak punya float di method publik dan selalu meminta aturan pembulatan', function () {
        $berpembulatan = [];

        foreach (new ReflectionClass(Rupiah::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            expect((string) $method->getReturnType())->not->toContain('float');

            foreach ($method->getParameters() as $parameter) {
                expect((string) $parameter->getType())->not->toContain('float');

                if ((string) $parameter->getType() === RoundingRule::class) {
                    expect($parameter->isOptional())->toBeFalse();
                    $berpembulatan[] = $method->getName();
                }
            }
        }

        expect($berpembulatan)->toEqualCanonicalizing(['percentage', 'multipliedByFactor', 'prorate', 'roundToMultipleOf']);
    });

    it('tidak membocorkan nominal lewat exception', function (Closure $operasi) {
        $lama = ini_set('zend.exception_ignore_args', '0');

        try {
            $operasi();
            $this->fail('Seharusnya melempar exception.');
        } catch (InvalidArgumentException|OverflowException $e) {
            // Bentuk string mencakup pesan, exception sebelumnya, dan argumen di stack trace.
            expect((string) $e)->not->toContain('98765')
                ->and($e->getPrevious())->toBeNull();
        } finally {
            ini_set('zend.exception_ignore_args', $lama);
        }
    })->with([
        'string berdesimal' => [fn () => Rupiah::of('98765.50')],
        'float' => [fn () => Rupiah::of(98765.5)],
        'string terlalu besar' => [fn () => Rupiah::of('98765000000000000000')],
        'hasil terlalu besar' => [fn () => Rupiah::of(9_876_500_000_000_000)->times(10_000)],
    ]);
});

it('memformat gaya Indonesia', function (int $nilai, string $hasil) {
    expect(Rupiah::of($nilai)->format())->toBe($hasil);
})->with([
    [7_500_000, 'Rp7.500.000'],
    [-2_500, '-Rp2.500'],
    [0, 'Rp0'],
    [999, 'Rp999'],
    [-999, '-Rp999'],
    [1_000, 'Rp1.000'],
    [PHP_INT_MAX, 'Rp9.223.372.036.854.775.807'],
    [PHP_INT_MIN, '-Rp9.223.372.036.854.775.808'],
]);

it('diserialisasi ke JSON sebagai bilangan bulat', function () {
    expect(json_encode(['a' => Rupiah::of(7_500_000), 'b' => Rupiah::of(-2_500), 'c' => Rupiah::of(PHP_INT_MAX)]))
        ->toBe('{"a":7500000,"b":-2500,"c":9223372036854775807}');
});
