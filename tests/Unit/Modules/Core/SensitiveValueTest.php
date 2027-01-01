<?php

// Semua nomor di sini karangan. Kode wilayah 99 tidak ada, jadi NIK-nya fiktif.

use App\Modules\Core\Contracts\InvalidSensitiveValue;
use App\Modules\Core\Contracts\SensitiveValue;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

const NIK_NILAI_SENSITIF = '9971054505900005';

/** Menangkap penolakan beserta argumen jejaknya, tanpa frame milik Pest. */
function tolakNilaiSensitif(SensitiveValue $jenis, mixed $nilai): ?InvalidSensitiveValue
{
    try {
        $jenis->normalize($nilai);

        return null;
    } catch (InvalidSensitiveValue $galat) {
        $jejak = $galat->getTrace();
        $batas = array_search(__FUNCTION__, array_column($jejak, 'function'), true);
        new ReflectionProperty(Exception::class, 'trace')->setValue($galat, array_slice($jejak, 0, $batas));

        return $galat;
    }
}

/** @return list<string> Potongan enam karakter dari $nilai yang terlihat di $isi, termasuk di argumen jejaknya. */
function bocorNilaiSensitif(mixed $isi, string $nilai): array
{
    $tampak = new CliDumper()->dump(new VarCloner()->cloneVar($isi), true).print_r($isi, true).$isi;
    $potongan = array_map(fn (int $awal) => substr($nilai, $awal, 6), range(0, strlen($nilai) - 6));

    return array_values(array_filter($potongan, fn (string $satu) => str_contains($tampak, $satu)));
}

/** @param list<string> $ketikan */
function expectDitolakNilaiSensitif(SensitiveValue $jenis, string $alasan, array $ketikan): void
{
    foreach ($ketikan as $satu) {
        $galat = tolakNilaiSensitif($jenis, $satu);

        expect($galat?->getMessage())->toBe("{$jenis->label()} ditolak: {$alasan}.", json_encode($satu))
            ->and(bocorNilaiSensitif($galat, $satu))->toBe([])
            ->and($jenis->normalizeForSearch($satu))->toBeNull();
    }
}

beforeEach(function () {
    // php.ini produksi sudah membuang argumen; dinyalakan supaya tes ini benar-benar menguji kode.
    $this->semula = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->semula);
});

dataset('contoh nilai sensitif', [
    'NIK' => [SensitiveValue::Nik, NIK_NILAI_SENSITIF],
    'rekening' => [SensitiveValue::BankAccount, '0099123456'],
    'BPJS Kesehatan' => [SensitiveValue::BpjsHealth, '0009912345678'],
    'BPJS Ketenagakerjaan' => [SensitiveValue::BpjsEmployment, '099J1234567'],
    'paspor' => [SensitiveValue::Passport, 'UJI991234'],
    'izin tinggal' => [SensitiveValue::ResidencePermit, '99UJI2345678'],
    'NPWP 15 angka' => [SensitiveValue::Npwp, '999999999123456'],
    'NPWP 16 angka' => [SensitiveValue::Npwp, '0999999999123456'],
]);

it('menerima panjang yang pas saja, dan mempertahankan nol di depan', function (SensitiveValue $jenis, int $min, int $maks, string $pesan) {
    $angka = fn (int $panjang) => substr('0099123456789912345678991234567', 0, $panjang);

    foreach ([$min, $maks] as $pas) {
        expect($jenis->normalize($angka($pas)))->toBe($angka($pas));
    }

    foreach ([1, $min - 1, $maks + 1] as $salah) {
        expect(tolakNilaiSensitif($jenis, $angka($salah))?->getMessage())->toBe($pesan)
            ->and($jenis->normalizeForSearch($angka($salah)))->toBeNull();
    }
})->with([
    'NIK' => [SensitiveValue::Nik, 16, 16, 'NIK ditolak: harus tepat 16 angka.'],
    'rekening' => [SensitiveValue::BankAccount, 6, 20, 'Nomor rekening ditolak: harus 6 sampai 20 angka.'],
    'BPJS Kesehatan' => [SensitiveValue::BpjsHealth, 13, 13, 'Nomor BPJS Kesehatan ditolak: harus tepat 13 angka.'],
    'BPJS Ketenagakerjaan' => [SensitiveValue::BpjsEmployment, 11, 11, 'Nomor BPJS Ketenagakerjaan ditolak: harus tepat 11 angka atau huruf A sampai Z.'],
    'paspor' => [SensitiveValue::Passport, 5, 20, 'Nomor paspor ditolak: harus 5 sampai 20 angka atau huruf A sampai Z.'],
    'izin tinggal' => [SensitiveValue::ResidencePermit, 5, 30, 'Nomor izin tinggal ditolak: harus 5 sampai 30 angka atau huruf A sampai Z.'],
    'NPWP' => [SensitiveValue::Npwp, 15, 16, 'NPWP ditolak: harus 15 atau 16 angka.'],
]);

it('menghasilkan nilai yang sama saat menyimpan dan mencari, apa pun pemisahnya', function (SensitiveValue $jenis, string $baku) {
    $pemisah = [
        // Spasi dan karakter kontrol.
        ' ', "\t", "\r\n", "\0", "\x7F", "\u{85}", "\u{A0}", "\u{2007}", "\u{2028}", "\u{202F}", "\u{3000}",
        // Tak terlihat: soft hyphen, penanda arah, lebar nol, BOM, pengisi Hangul, pemilih variasi, tag.
        "\u{AD}", "\u{34F}", "\u{61C}", "\u{115F}", "\u{1160}", "\u{180E}", "\u{200B}", "\u{200D}", "\u{202E}", "\u{2060}",
        "\u{2066}", "\u{3164}", "\u{FE0F}", "\u{FEFF}", "\u{FFA0}", "\u{E0020}", "\u{E0100}",
        // Tanda baca.
        '-', "\u{2010}", "\u{2011}", '.', ',', '/', '(', ')',
    ];

    foreach ($pemisah as $satu) {
        $ketikan = $satu.substr($baku, 0, 4).$satu.$satu.substr($baku, 4).$satu;
        $hasil[bin2hex($satu)] = [$jenis->normalize($ketikan), $jenis->normalizeForSearch($ketikan)];
    }

    expect(array_filter($hasil, fn (array $dua) => $dua !== [$baku, $baku]))->toBe([])
        ->and($jenis->normalize($baku))->toBe($baku);
})->with('contoh nilai sensitif');

it('menyamakan huruf di jenis yang boleh memuat huruf', function () {
    expect(SensitiveValue::BpjsEmployment->normalize('99jk-000001z'))->toBe('99JK000001Z')
        ->and(SensitiveValue::BpjsEmployment->normalize('99JK000001Z'))->toBe('99JK000001Z')
        ->and(SensitiveValue::BpjsEmployment->normalizeForSearch('99Jk000001z'))->toBe('99JK000001Z')
        ->and(SensitiveValue::Passport->normalize('uji-99 12z'))->toBe('UJI9912Z')
        ->and(SensitiveValue::Passport->normalizeForSearch('Uji9912z'))->toBe('UJI9912Z')
        ->and(SensitiveValue::ResidencePermit->normalize('99uji/001-w'))->toBe('99UJI001W')
        ->and(SensitiveValue::ResidencePermit->normalizeForSearch('99Uji001w'))->toBe('99UJI001W');
});

it('menganggap null, teks kosong, dan pemisah saja sebagai kosong', function (SensitiveValue $jenis) {
    foreach ([null, '', ' ', "\u{A0}\u{200B}\n", '-', '( / )'] as $kosong) {
        expect($jenis->normalize($kosong))->toBeNull()->and($jenis->normalizeForSearch($kosong))->toBeNull();
    }

    expect(tolakNilaiSensitif($jenis, '0'))->not->toBeNull();
})->with('contoh nilai sensitif');

it('menolak yang bukan teks', function (SensitiveValue $jenis, string $baku) {
    $objek = new class($baku) implements Stringable
    {
        public function __construct(private string $isi) {}

        public function __toString(): string
        {
            return $this->isi;
        }
    };

    foreach ([9971054505900005, 0, 9971054505900005.0, true, false, [$baku], [], $objek] as $bukanTeks) {
        $galat = tolakNilaiSensitif($jenis, $bukanTeks);

        expect($galat?->getMessage())->toEndWith(' ditolak: harus berupa teks.')
            ->and(bocorNilaiSensitif($galat, $baku))->toBe([])
            ->and(bocorNilaiSensitif($galat, NIK_NILAI_SENSITIF))->toBe([])
            ->and($jenis->normalizeForSearch($bukanTeks))->toBeNull();
    }
})->with('contoh nilai sensitif');

it('menolak akhiran .0 dan .00 dari Excel, juga bila tertutup pemisah lain', function (SensitiveValue $jenis, string $baku) {
    // Tanpa penolakan ini, membuang titiknya menghasilkan panjang yang sah.
    [$satuNol, $duaNol] = [substr($baku, 0, -1).'.0', substr($baku, 0, -2).'.00'];
    $ketikan = [$satuNol, $duaNol, "({$satuNol})", ". {$satuNol}", substr($satuNol, 0, -1).' 0', substr($duaNol, 0, -1)."\u{200B}0"];
    foreach ([' ', "\u{A0}", "\u{200B}", "\n", '-', ',', '/', ')', '.'] as $penutup) {
        array_push($ketikan, $satuNol.$penutup, $duaNol.$penutup);
    }

    foreach ($ketikan as $satu) {
        expect(tolakNilaiSensitif($jenis, $satu)?->getMessage())->toEndWith(' ditolak: berakhiran .0 atau .00 dari Excel, isi ulang sebagai teks.')
            ->and($jenis->normalizeForSearch($satu))->toBeNull();
    }
})->with('contoh nilai sensitif');

it('menerima titik dan nol yang bukan akhiran Excel', function () {
    expect(SensitiveValue::BankAccount->normalize('0099.0123.05'))->toBe('0099012305')
        ->and(SensitiveValue::BankAccount->normalize('99.123.000'))->toBe('99123000');
});

it('menolak akhiran ,0 dan ,00 dari Excel berbahasa Indonesia', function (SensitiveValue $jenis, string $baku) {
    [$satuNol, $duaNol] = [substr($baku, 0, -1).',0', substr($baku, 0, -2).',00'];
    $ketikan = [strtolower($satuNol), "({$satuNol})", substr($satuNol, 0, -1).' 0', substr($duaNol, 0, -1)."\u{200B}0", substr($baku, 0, -2).'.0,0'];
    foreach (['', ' ', "\u{A0}", "\n", '-', ',', '/', ')', '.'] as $penutup) {
        array_push($ketikan, $satuNol.$penutup, $duaNol.$penutup);
    }

    expectDitolakNilaiSensitif($jenis, 'berakhiran ,0 atau ,00 dari Excel, isi ulang sebagai teks', $ketikan);
})->with('contoh nilai sensitif');

it('menolak rekening yang berisi dua nomor atau lebih, apa pun pemisahnya', function (string $pemisah) {
    $gabung = fn (string ...$kelompok) => implode($pemisah, $kelompok);

    expectDitolakNilaiSensitif(SensitiveValue::BankAccount, 'berisi lebih dari satu nomor, isi satu rekening saja', [
        $gabung('0099123456', '0099654321'), $gabung('009912', '009934'), $gabung('009912', '009934', '009956'), $gabung('009912', '34', '009956'),
    ]);

    // Tepat di bawah batasnya, dan jenis lain tidak terkena aturan ini.
    expect(SensitiveValue::BankAccount->normalize($gabung('009912', '34567')))->toBe('00991234567')
        ->and(SensitiveValue::BankAccount->normalize($gabung('00991', '2345678')))->toBe('009912345678')
        ->and(SensitiveValue::Nik->normalize($gabung('99710545', '05900005')))->toBe(NIK_NILAI_SENSITIF)
        ->and(SensitiveValue::BpjsHealth->normalize($gabung('0009912', '345678')))->toBe('0009912345678');
})->with([' ', "\n", '/', ' / ', ',', ', ', '.', '-', ') (', "\u{A0}", "\u{200B}", "\0"]);

it('menolak dua rekening berkelompok pendek yang dipisah garis miring, koma, atau baris baru', function (string $tanda) {
    foreach ([$tanda, " {$tanda} ", "\u{A0}{$tanda}\t"] as $pemisah) {
        expectDitolakNilaiSensitif(SensitiveValue::BankAccount, 'berisi lebih dari satu nomor, isi satu rekening saja', [
            "1234-567-890{$pemisah}0987-654-321", "1234.567 890{$pemisah}0987 654.321", "123-456{$pemisah}654-321",
            "123-456{$pemisah}654-321{$pemisah}0099-88", "123-456{$pemisah}7{$pemisah}654-321",
        ]);

        // Tepat di bawah batasnya, dan jenis lain tidak terkena aturan ini.
        expect(SensitiveValue::BankAccount->normalize("123-45{$pemisah}0987-654-321"))->toBe('123450987654321')
            ->and(SensitiveValue::BankAccount->normalize("1234-567-890{$pemisah}543-21"))->toBe('123456789054321')
            ->and(SensitiveValue::BankAccount->normalize("123-45{$pemisah}543-21{$pemisah}678-90"))->toBe('123455432167890')
            ->and(SensitiveValue::Nik->normalize("9971-0545{$pemisah}0590-0005"))->toBe(NIK_NILAI_SENSITIF)
            ->and(SensitiveValue::BpjsHealth->normalize("000-9912{$pemisah}345-678"))->toBe('0009912345678');
        expectDitolakNilaiSensitif(SensitiveValue::BpjsEmployment, 'harus tepat 11 angka atau huruf A sampai Z', ["099-123{$pemisah}456-789"]);
    }
})->with([
    'garis miring' => ['/'], 'koma' => [','], 'LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"], 'baris baru dari Word' => ["\v"], 'U+2028' => ["\u{2028}"],
]);

it('membedakan tanda yang memisahkan dua rekening dari tanda yang hanya mengelompokkan', function () {
    expectDitolakNilaiSensitif(SensitiveValue::BankAccount, 'berisi lebih dari satu nomor, isi satu rekening saja', [
        '1234,567,890 / 0987,654,321', "1234,567,890\n0987,654,321", '1234/567/890, 0987/654/321',
    ]);

    foreach (['123,456,789,012', '123/456/789/012', "123\n456\n789\n012"] as $ketikan) {
        expect(SensitiveValue::BankAccount->normalize($ketikan))->toBe('123456789012');
    }
});

it('menolak dua nomor paspor atau izin tinggal dalam satu isian', function (SensitiveValue $jenis) {
    expectDitolakNilaiSensitif($jenis, 'berisi lebih dari satu nomor, isi satu nomor saja', ['X0099123 / X0099456', "X0099123\nX0099456", '009912, 009934']);

    // Tepat di bawah batasnya.
    expect($jenis->normalize('X009912/3'))->toBe('X0099123')
        ->and($jenis->normalize('X00991/X009934'))->toBe('X00991X009934');
})->with([SensitiveValue::Passport, SensitiveValue::ResidencePermit]);

it('menolak dua nomor paspor atau izin tinggal yang baru terlihat setelah pemisahnya dibuang', function (SensitiveValue $jenis) {
    expectDitolakNilaiSensitif($jenis, 'berisi lebih dari satu nomor, isi satu nomor saja', ['X00991-2 X00993-4', 'x0099.12 x009934', '00-99-12A00-99-34', 'X009912X009934']);

    foreach (['X00991-2 X0099-3' => 'X009912X00993', 'X 0099-1234' => 'X00991234', '2C99-UJ 1234567-A' => '2C99UJ1234567A'] as $ketikan => $baku) {
        expect($jenis->normalize($ketikan))->toBe($baku);
    }
})->with([SensitiveValue::Passport, SensitiveValue::ResidencePermit]);

// Yang tersimpan dirapikan lagi saat index-nya diperiksa atau dihitung ulang. Satu yang ditolak membatalkan semuanya.
it('menerima lagi hasil yang sudah dirapikan, tanpa mengubahnya', function (SensitiveValue $jenis) {
    // Berbenih, supaya setiap putaran menguji ketikan yang sama. Kode wilayah 99 tidak ada.
    $acak = new Randomizer(new Mt19937(228));
    [$diterima, $berubah] = [0, []];

    for ($putaran = 0; $putaran < 5000; $putaran++) {
        $ketikan = '99'.$acak->getBytesFromString('0123456789012345678901234567890123456789AX-. /,', $acak->getInt(3, 32));
        $hasil = $jenis->normalizeForSearch($ketikan);
        $diterima += (int) ($hasil !== null);

        if ($hasil !== $jenis->normalizeForSearch($hasil)) {
            $berubah[] = $ketikan;
        }
    }

    expect($diterima)->toBeGreaterThan(0)->and($berubah)->toBe([]);
})->with(SensitiveValue::cases());

it('menolak paspor dan izin tinggal yang bukan nomor atau disamarkan', function (SensitiveValue $jenis) {
    expectDitolakNilaiSensitif($jenis, 'tidak memuat angka', ['BELUM ADA', 'belum-ada', 'XXXXX']);
    expectDitolakNilaiSensitif($jenis, 'berupa notasi ilmiah dari Excel, isi ulang sebagai teks', ['1.2345678E10', '1,23e-11']);
    expectDitolakNilaiSensitif($jenis, 'disamarkan dengan huruf X, isi nomor lengkapnya', ['UJI99XXX1', '99-x-x-x-12']);

    expect($jenis->normalize('99XX12E10'))->toBe('99XX12E10');
})->with([SensitiveValue::Passport, SensitiveValue::ResidencePermit]);

it('menerima rekening berformat wajar', function (string $ketikan, string $baku) {
    expect(SensitiveValue::BankAccount->normalize($ketikan))->toBe($baku)
        ->and(SensitiveValue::BankAccount->normalizeForSearch($ketikan))->toBe($baku);
})->with([['0123-01-000123-50-0', '012301000123500'], ['123-00-0123456-7', '1230001234567'], ['0099,0123,05', '0099012305'], ['99.123,000', '99123000']]);

it('menolak BPJS Ketenagakerjaan yang bukan nomor atau disamarkan', function (string $alasan, array $ketikan) {
    expectDitolakNilaiSensitif(SensitiveValue::BpjsEmployment, $alasan, $ketikan);
})->with([
    'tanpa angka' => ['tidak memuat angka', ['BELUM DAFTAR', 'belum-daftar', "Belum,\u{A0}Daftar.", 'XXXXXXXXXXX']],
    'notasi ilmiah' => ['berupa notasi ilmiah dari Excel, isi ulang sebagai teks', [
        '1.2345678E10', '1,2345678e10', '1.2345678E-10', '-1,2345678E10', '(1.2345678E10)', '1.2345678 E10', '1.2345678E10.', ',1.2345678e10,', '12.345678E10',
    ]],
    'tiga X' => ['disamarkan dengan huruf X, isi nomor lengkapnya', [
        '1234XXX8901', '1234xxx8901', '1234-X-X-X-8901', '1234.x,X x/8901', "1234X\u{200B}XX8901", 'XXX12345678', '12345678xxx', '123XXXXX901',
    ]],
]);

it('tetap menerima nomor lama BPJS Ketenagakerjaan yang mirip', function (string $ketikan, string $baku) {
    expect(SensitiveValue::BpjsEmployment->normalize($ketikan))->toBe($baku);
})->with([
    ['12345678e10', '12345678E10'], ['99-12345678-E', '9912345678E'], ['99.123.45E678', '9912345E678'], ['1.2345678F10', '12345678F10'],
    ['1234xx78901', '1234XX78901'], ['12XX45XX901', '12XX45XX901'], ['ABCDEFGHIJ1', 'ABCDEFGHIJ1'],
]);

it('menolak karakter lain, bukan membersihkannya diam-diam', function (SensitiveValue $jenis, string $nilai) {
    expect(tolakNilaiSensitif($jenis, $nilai)?->getMessage())->toContain(' ditolak: harus ')
        ->and($jenis->normalizeForSearch($nilai))->toBeNull();
})->with(function () {
    $contoh = [
        [SensitiveValue::Nik, NIK_NILAI_SENSITIF],
        [SensitiveValue::BankAccount, '0099123456'],
        [SensitiveValue::BpjsHealth, '0009912345678'],
        [SensitiveValue::BpjsEmployment, '09912345678'],
        [SensitiveValue::Passport, 'UJI991234'],
        [SensitiveValue::ResidencePermit, '99UJI2345678'],
        [SensitiveValue::Npwp, '0999999999123456'],
    ];

    foreach ($contoh as [$jenis, $baku]) {
        yield "{$jenis->name} notasi ilmiah" => [$jenis, '9.97E+15'];
        yield "{$jenis->name} disamarkan" => [$jenis, substr_replace($baku, '****', 4, 4)];

        // Digit Arab, digit lebar penuh, huruf non-ASCII, dan tanda yang tidak ada di daftar pemisah.
        foreach (['٣', '３', 'É', 'ı', 'А', '+', '*', '_', "'"] as $asing) {
            yield "{$jenis->name} diganti {$asing}" => [$jenis, substr_replace($baku, $asing, 5, 1)];
            yield "{$jenis->name} ditambah {$asing}" => [$jenis, $baku.$asing];
        }

        foreach (in_array($jenis, [SensitiveValue::Nik, SensitiveValue::BankAccount, SensitiveValue::BpjsHealth, SensitiveValue::Npwp], true) ? ['O', 'o', 'A', 'z'] : [] as $huruf) {
            yield "{$jenis->name} huruf {$huruf}" => [$jenis, substr_replace($baku, $huruf, 5, 1)];
        }
    }
});

it('menolak UTF-8 rusak, bukan menganggapnya kosong', function (SensitiveValue $jenis, string $baku) {
    foreach (["{$baku}\xA0", "\xFF", "\xC3", "\xED\xA0\x80"] as $rusak) {
        expect(tolakNilaiSensitif($jenis, $rusak)?->getMessage())->toEndWith(' ditolak: teksnya rusak, bukan UTF-8.')
            ->and($jenis->normalizeForSearch($rusak))->toBeNull();
    }
})->with('contoh nilai sensitif');

it('tidak memperlihatkan nilai di pesan maupun jejak', function (SensitiveValue $jenis, string $baku) {
    foreach (["{$baku}\xFF", "{$baku}.0", "{$baku}*", str_repeat($baku, 3)] as $salah) {
        $galat = tolakNilaiSensitif($jenis, $salah);

        expect($galat?->type)->toBe($jenis)
            ->and($galat->getPrevious())->toBeNull()
            ->and(bocorNilaiSensitif($galat, $baku))->toBe([]);
    }

    // Pemeriksanya sendiri memang mengenali nilai di argumen jejak. Hanya frame $lempar yang disisakan,
    // karena frame Pest di bawahnya membuat print_r() dan dump() mencetak seluruh isi Pest.
    $lempar = fn (string $nilai) => throw new LogicException;
    expect(fn () => $lempar($baku))->toThrow(function (LogicException $galat) use ($baku, $lempar) {
        new ReflectionProperty(Exception::class, 'trace')->setValue($galat, array_slice($galat->getTrace(), 0, 1));

        expect(array_column($galat->getTrace(), 'function'))->toBe([new ReflectionFunction($lempar)->getName()])
            ->and($galat->getTrace()[0]['args'])->toBe([$baku])
            ->and(bocorNilaiSensitif($galat, $baku))->not->toBe([]);
    });
})->with('contoh nilai sensitif');

it('merahasiakan setiap parameter, termasuk yang exception-nya ditangkap sendiri', function () {
    foreach (new ReflectionEnum(SensitiveValue::class)->getMethods() as $method) {
        foreach ($method->isInternal() ? [] : $method->getParameters() as $parameter) {
            $rahasia["{$method->name}:{$parameter->name}"] = $parameter->getAttributes(SensitiveParameter::class) !== [];
        }
    }

    expect($rahasia)->not->toBeEmpty()->not->toContain(false);
});

it('tidak mengubah nama jenis yang dipakai blind index', function (string $nama, SensitiveValue $jenis) {
    expect($jenis->value)->toBe($nama);
})->with([
    ['nik', SensitiveValue::Nik],
    ['bank_account', SensitiveValue::BankAccount],
    ['bpjs_health', SensitiveValue::BpjsHealth],
    ['bpjs_employment', SensitiveValue::BpjsEmployment],
    ['passport', SensitiveValue::Passport],
    ['residence_permit', SensitiveValue::ResidencePermit],
    ['npwp', SensitiveValue::Npwp],
    ['case_number', SensitiveValue::CaseNumber],
]);

it('selalu menolak nomor pengisi di kolom NPWP dan NIK', function (SensitiveValue $jenis, string $alasan, array $ketikan) {
    expectDitolakNilaiSensitif($jenis, $alasan, ['9990000000999000', '9990.0000 0099-9000', '0000000000000000', '0000 0000 0000 0000', ...$ketikan]);
})->with([
    'NPWP' => [SensitiveValue::Npwp, 'ini bukan NPWP karyawan, kosongkan saja', ['000000000000000', '00.000.000.0-000.000']],
    'NIK' => [SensitiveValue::Nik, 'ini bukan NIK karyawan, isi NIK yang sebenarnya', []],
]);

it('tetap menerima nomor pengisi di jenis lain, dan nol yang salah panjang ditolak karena panjangnya', function () {
    foreach ([SensitiveValue::BankAccount, SensitiveValue::Passport, SensitiveValue::ResidencePermit] as $jenis) {
        expect($jenis->normalize('9990000000999000'))->toBe('9990000000999000')
            ->and($jenis->normalize('0000000000000000'))->toBe('0000000000000000');
    }

    expectDitolakNilaiSensitif(SensitiveValue::Npwp, 'harus 15 atau 16 angka', [str_repeat('0', 14), str_repeat('0', 17)]);
    expectDitolakNilaiSensitif(SensitiveValue::Nik, 'harus tepat 16 angka', [str_repeat('0', 15), str_repeat('0', 17)]);
});

it('menyamakan NPWP 15 dan 16 angka hanya untuk index, tanpa mengubah jenis lain', function (SensitiveValue $jenis, string $baku) {
    expect($jenis->indexForm($baku))->toBe($jenis === SensitiveValue::Npwp ? '0999999999123456' : $baku)
        // Panjang yang sama di jenis lain tidak ikut ditambah nol.
        ->and(SensitiveValue::BankAccount->indexForm('999999999123456'))->toBe('999999999123456');
})->with('contoh nilai sensitif');

it('mempertahankan bentuk asli nomor perkara', function (string $ketikan, string $baku) {
    expect(SensitiveValue::CaseNumber->normalize($ketikan))->toBe($baku)
        ->and(SensitiveValue::CaseNumber->normalize($baku))->toBe($baku)
        ->and(SensitiveValue::CaseNumber->normalizeForSearch($ketikan))->toBe($baku);
})->with([
    'utuh' => ['99/Pdt.Sus-PHI/2099/PN Uji', '99/Pdt.Sus-PHI/2099/PN Uji'],
    'semua tanda yang boleh' => ['No. 99/Uji-A (b): c, 2099', 'No. 99/Uji-A (b): c, 2099'],
    'mirip akhiran Excel, notasi ilmiah, dan samaran' => ['1.5E10/XXX/99.0', '1.5E10/XXX/99.0'],
    'akhiran koma nol' => ['99,00', '99,00'],
    'nomor pengisi' => ['0000000000000000', '0000000000000000'],
    'dua nomor panjang' => ['990011 / 990022', '990011 / 990022'],
    'tanda hubung dari Word' => ["99/Sus\u{2013}PHI\u{2014}A\u{2011}B\u{FF0D}C", '99/Sus-PHI-A-B-C'],
    'spasi dan baris baru' => [" \t99/Uji \u{A0}\r\n 2099\0/PN\u{3000}Uji\u{2028}", '99/Uji 2099 /PN Uji'],
    'tak terlihat' => ["\u{FEFF}99/\u{200B}U\u{AD}ji \u{2060} 2099\u{202E}", '99/Uji 2099'],
    'panjang pas 100' => [' '.str_repeat('9a', 50).' ', str_repeat('9a', 50)],
]);

it('menolak nomor perkara yang salah tanpa menyebut nilainya', function () {
    $jenis = SensitiveValue::CaseNumber;
    $karakter = 'hanya boleh berisi huruf, angka, spasi, dan tanda . , / - ( ) :';

    expectDitolakNilaiSensitif($jenis, 'lebih dari 100 karakter', [str_repeat('9a', 50).'b']);
    expectDitolakNilaiSensitif($jenis, 'tidak memuat angka', ['belum terbit', '(-.,/:)', '- / - / -']);
    expectDitolakNilaiSensitif($jenis, $karakter, [
        '99/Uji_2099', "99/Uji'2099", '99/Uji*2099', '99/Uji#2099', '99/Ujié2099', '99/Ujı/2099', '٣٣/Uji/٣٣', '９９/Uji/2099', "99/Uji\u{2212}2099", '<b>99</b>',
    ]);
    expectDitolakNilaiSensitif($jenis, 'teksnya rusak, bukan UTF-8', ["99/Uji/2099\xA0", "\xED\xA0\x80/99/Uji"]);

    foreach ([99, 99.5, true, ['99/Uji']] as $bukanTeks) {
        expect(tolakNilaiSensitif($jenis, $bukanTeks)?->getMessage())->toBe('Nomor perkara ditolak: harus berupa teks.');
    }

    foreach ([null, '', " \u{A0}\u{200B}\n"] as $kosong) {
        expect($jenis->normalize($kosong))->toBeNull();
    }
});

it('mencari nomor perkara tanpa membedakan besar huruf dan pemisah, tetapi tetap membedakan kelompoknya', function () {
    $index = fn (string $ketikan): string => SensitiveValue::CaseNumber->indexForm(SensitiveValue::CaseNumber->normalize($ketikan));

    expect($index('99/Pdt.Sus-PHI/2099/PN Jkt.Pst'))->toBe('99 PDT SUS PHI 2099 PN JKT PST')
        ->and($index('(99) pdt sus phi, 2099: pn jkt pst.'))->toBe('99 PDT SUS PHI 2099 PN JKT PST')
        ->and($index('1/23'))->toBe('1 23')->and($index('12/3'))->toBe('12 3');
});
