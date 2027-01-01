<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use Brick\Math\BigDecimal;

/**
 * Memeriksa satu baris parameter regulasi hasil json_decode($teks, associative: true).
 *
 * Masalah dikembalikan sebagai teks, tidak pernah dilempar, supaya masalah dari semua baris bisa
 * dikumpulkan. Tiap kolom menghasilkan paling banyak satu masalah.
 */
final class RegulationRowParser
{
    /** Kolom di README bagian "Bentuk file data", dengan jenis isinya. */
    public const array COLUMNS = [
        'kode' => 'kode',
        'parameter' => 'teks',
        'kategori' => 'teks',
        'nilai' => 'desimal',
        'satuan' => 'teks',
        'batas_bawah' => 'desimal',
        'batas_atas' => 'desimal',
        'satuan_batas' => 'teks',
        'berlaku_sejak' => 'tanggal',
        'berlaku_sampai' => 'tanggal',
        'dasar_hukum' => 'teks',
        'sumber' => 'teks',
        'diverifikasi_oleh' => 'daftar',
        'tanggal_verifikasi' => 'tanggal',
    ];

    private const array REQUIRED = [
        'kode', 'nilai', 'satuan', 'berlaku_sejak', 'dasar_hukum', 'diverifikasi_oleh', 'tanggal_verifikasi',
    ];

    /** \p{Z} pemisah, \p{C} kendali dan format. Sisanya karakter tak terlihat yang di Unicode tergolong huruf, tanda, atau simbol. */
    private const string INVISIBLE = '/[\p{Z}\p{C}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180D}\x{180F}'
        .'\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}]/u';

    /** Hanya ASCII, supaya dua kode yang tampak sama tidak pernah dianggap berbeda. */
    private const string CODE = '/^[A-Za-z0-9_]++(\.[A-Za-z0-9_]++)*+\z/';

    /**
     * @return RegulationRow|non-empty-list<string> Baris yang bersih, atau daftar masalahnya.
     */
    public function parse(mixed $row): RegulationRow|array
    {
        if (! is_array($row) || array_is_list($row)) {
            return ['(baris tanpa kode): baris harus berupa objek dengan '.count(self::COLUMNS).' kolom'];
        }

        $problems = [];

        foreach (self::COLUMNS as $column => $type) {
            $problem = array_key_exists($column, $row)
                ? $this->columnProblem($type, $row[$column], in_array($column, self::REQUIRED, true))
                : 'tidak ada';

            if ($problem !== null) {
                $problems[$column] = "kolom '{$column}' {$problem}";
            }
        }

        // Kolom yang sudah bermasalah tidak ikut dibandingkan, supaya tidak muncul masalah turunan.
        $valid = array_diff_key($row, $problems);

        // Tanggal yang sah selalu YYYY-MM-DD, jadi urutan teksnya sama dengan urutan waktunya.
        if (isset($valid['berlaku_sejak'], $valid['berlaku_sampai'])
            && strcmp($valid['berlaku_sampai'], $valid['berlaku_sejak']) < 0) {
            $problems[] = "'berlaku_sampai' lebih awal dari 'berlaku_sejak'";
        }

        if (isset($valid['batas_bawah'], $valid['batas_atas'])
            && BigDecimal::of($valid['batas_atas'])->isLessThan(BigDecimal::of($valid['batas_bawah']))) {
            $problems[] = "'batas_atas' lebih kecil dari 'batas_bawah'";
        }

        foreach (array_keys(array_diff_key($row, self::COLUMNS)) as $unknown) {
            $problems[] = "kolom '".$this->printable((string) $unknown)."' tidak dikenal";
        }

        if ($problems === []) {
            return new RegulationRow(...$row);
        }

        $code = $row['kode'] ?? null;
        $name = is_string($code) && ! $this->isBlank($code) ? $this->printable($code) : '(baris tanpa kode)';

        return array_map(fn (string $problem): string => "{$name}: {$problem}", array_values($problems));
    }

    private function columnProblem(string $type, mixed $value, bool $required): ?string
    {
        if ($value === null) {
            return $required ? 'kosong' : null;
        }

        // Sebelum isBlank(), karena isBlank() ikut membuang NUL.
        if (is_string($value) && str_contains($value, "\0")) {
            return 'berisi karakter NUL';
        }

        if ($required && is_string($value) && $this->isBlank($value)) {
            return 'kosong';
        }

        return match ($type) {
            // Bukan "=== 1", karena preg_match() mengembalikan false untuk UTF-8 yang rusak.
            'kode' => match (true) {
                ! is_string($value) => 'harus teks',
                preg_match(self::INVISIBLE, $value) !== 0 => 'tidak boleh berisi spasi atau karakter tak terlihat',
                preg_match(self::CODE, $value) !== 1 => 'hanya boleh berisi huruf A-Z dan a-z (bukan huruf beraksen atau '
                    .'aksara lain yang mirip), angka, dan garis bawah, dengan satu titik di antara bagiannya',
                default => null,
            },
            'desimal' => $this->isDecimal($value) ? null : 'harus teks desimal, misalnya "2.5"',
            'tanggal' => $this->isDate($value) ? null : 'harus tanggal kalender yang sah berbentuk YYYY-MM-DD',
            'daftar' => $this->listProblem($value),
            default => match (true) {
                ! is_string($value) => 'harus teks',
                $this->isBlank($value) => 'berisi teks kosong, kolom kosong harus ditulis null',
                default => null,
            },
        };
    }

    private function listProblem(mixed $value): ?string
    {
        if ($value === []) {
            return 'kosong';
        }

        if (! is_array($value) || ! array_is_list($value) || ! array_all($value, fn (mixed $item): bool => is_string($item))) {
            return 'harus daftar teks';
        }

        if (array_any($value, fn (string $item): bool => str_contains($item, "\0"))) {
            return 'berisi karakter NUL';
        }

        return array_any($value, fn (string $item): bool => $this->isBlank($item)) ? 'berisi teks kosong' : null;
    }

    private function isDecimal(mixed $value): bool
    {
        return is_string($value) && preg_match('/^-?[0-9]++(\.[0-9]++)?\z/', $value) === 1;
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }

    /** Bukan empty(), karena empty("0") bernilai true. UTF-8 rusak menghasilkan null, jadi tidak dianggap kosong. */
    private function isBlank(string $value): bool
    {
        return preg_replace(self::INVISIBLE, '', $value) === '';
    }

    /** Spasi dan karakter tak terlihat ditulis sebagai escape, supaya kelihatan dan aman dicetak ke terminal dan log. */
    private function printable(string $value): string
    {
        $value = addcslashes($value, "\0..\37\177");
        $escape = fn (array $match): string => sprintf('\u{%04X}', mb_ord($match[0], 'UTF-8'));

        // null berarti UTF-8 rusak, jadi byte di luar ASCII ditulis sebagai oktal.
        return preg_replace_callback(self::INVISIBLE, $escape, $value) ?? addcslashes($value, "\200..\377");
    }
}
