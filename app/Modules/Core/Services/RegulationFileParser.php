<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\InvalidRegulationFile;
use JsonException;

/**
 * Memeriksa seluruh isi file parameter regulasi. Internal modul Core.
 *
 * Bila JSON-nya terbaca, semua masalah dikumpulkan dulu, baru dilempar sekaligus.
 */
final class RegulationFileParser
{
    private const int SCHEMA = 1;

    /** 'skema', 'jumlah', dan 'parameter'. */
    private const int ENVELOPE_KEYS = 3;

    /**
     * @return non-empty-list<RegulationRow> Semua baris, dalam urutan file.
     *
     * @throws InvalidRegulationFile
     */
    public function parse(string $json): array
    {
        try {
            $file = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidRegulationFile(['file bukan JSON yang sah: '.$exception->getMessage()]);
        }

        // Setelah json_decode, objek kosong tidak bisa dibedakan dari daftar kosong.
        if (! is_array($file) || array_is_list($file)) {
            throw new InvalidRegulationFile(["file harus berupa objek berisi 'skema', 'jumlah', dan 'parameter'"]);
        }

        $items = $file['parameter'] ?? null;
        $items = is_array($items) && array_is_list($items) ? $items : null;
        $problems = $this->envelopeProblems($file, $items);
        $rowParser = new RegulationRowParser;
        $rows = [];

        foreach ($items ?? [] as $index => $item) {
            $line = $index + 1;
            $row = $rowParser->parse($item);

            if ($row instanceof RegulationRow) {
                $rows[$line] = $row;
            } else {
                array_push($problems, ...array_map(fn (string $problem): string => "baris {$line}: {$problem}", $row));
            }
        }

        array_push($problems, ...$this->overlapProblems($rows), ...$this->caseProblems($rows));

        // Hanya bila belum ada masalah lain, karena kolom yang kurang atau berlebih ikut mengubah jumlah kunci.
        if ($problems === []) {
            $problems = $this->keyCountProblems($json, count($rows));
        }

        // $rows hanya bisa kosong bila sudah ada masalah.
        if ($problems !== [] || $rows === []) {
            throw new InvalidRegulationFile($problems);
        }

        return array_values($rows);
    }

    /**
     * @param  array<mixed>  $file
     * @param  list<mixed>|null  $items  null bila 'parameter' bukan daftar.
     * @return list<string>
     */
    private function envelopeProblems(array $file, ?array $items): array
    {
        $problems = [];

        if (! array_key_exists('skema', $file)) {
            $problems[] = "'skema' tidak ada";
        } elseif ($file['skema'] !== self::SCHEMA) {
            $problems[] = "'skema' harus angka bulat ".self::SCHEMA;
        }

        if (! array_key_exists('jumlah', $file)) {
            $problems[] = "'jumlah' tidak ada";
        } elseif (! is_int($file['jumlah'])) {
            $problems[] = "'jumlah' harus angka bulat";
        } elseif ($items !== null && $file['jumlah'] !== count($items)) {
            $problems[] = "'jumlah' berisi {$file['jumlah']}, tetapi banyaknya baris ".count($items);
        }

        if (! array_key_exists('parameter', $file)) {
            $problems[] = "'parameter' tidak ada";
        } elseif ($items === null) {
            $problems[] = "'parameter' harus daftar baris";
        } elseif ($items === []) {
            $problems[] = "'parameter' kosong, file harus berisi paling sedikit satu baris";
        }

        return $problems;
    }

    /**
     * Dihitung dari teks aslinya, karena json_decode() membuang kunci ganda tanpa pemberitahuan.
     *
     * @param  string  $json  JSON yang sah.
     * @return list<string>
     */
    private function keyCountProblems(string $json, int $rowCount): array
    {
        // Di JSON yang sah, teks yang diikuti titik dua pasti kunci. Teks lain ikut dicocokkan supaya isinya terlewati.
        if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"(\s*+:)?/s', $json, $matches) === false) {
            return ['jumlah kunci di file tidak bisa dihitung: '.preg_last_error_msg()];
        }

        $found = count(array_filter($matches[1]));
        $expected = self::ENVELOPE_KEYS + count(RegulationRowParser::COLUMNS) * $rowCount;

        return $found === $expected ? [] : [
            "file berisi {$found} kunci, seharusnya {$expected}. Kemungkinan ada kunci ganda, kunci tak dikenal, "
            ."atau 'parameter' yang bukan daftar",
        ];
    }

    /**
     * @param  array<int, RegulationRow>  $rows  Nomor baris => baris.
     * @return list<string>
     */
    private function overlapProblems(array $rows): array
    {
        $problems = [];
        // "9999-12-31" adalah tanggal terbesar yang diterima RegulationRowParser.
        $end = fn (RegulationRow $row): string => $row->berlaku_sampai ?? '9999-12-31';

        // Kode angka menjadi int sebagai key array, jadi kode selalu dibaca dari barisnya.
        foreach ($this->groupBy($rows, fn (RegulationRow $row): string => $row->kode) as $group) {
            uasort($group, fn (RegulationRow $a, RegulationRow $b): int => strcmp($a->berlaku_sejak, $b->berlaku_sejak)
                ?: strcmp($end($a), $end($b)));

            // Dibandingkan dengan akhir terjauh sejauh ini, karena baris sebelumnya bisa berakhir lebih cepat.
            $furthest = array_key_first($group);

            foreach (array_slice($group, 1, preserve_keys: true) as $line => $row) {
                if (strcmp($row->berlaku_sejak, $end($group[$furthest])) <= 0) {
                    $problems[] = "baris {$furthest} dan {$line}: {$row->kode}: masa berlaku bertumpuk "
                        ."(sejak {$group[$furthest]->berlaku_sejak} dan sejak {$row->berlaku_sejak})";
                }

                if (strcmp($end($row), $end($group[$furthest])) > 0) {
                    $furthest = $line;
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<int, RegulationRow>  $rows  Nomor baris => baris.
     * @return list<string>
     */
    private function caseProblems(array $rows): array
    {
        $problems = [];

        foreach ($this->groupBy($rows, fn (RegulationRow $row): string => mb_convert_case($row->kode, MB_CASE_FOLD, 'UTF-8')) as $group) {
            $first = $group[array_key_first($group)]->kode;

            if (array_any($group, fn (RegulationRow $row): bool => $row->kode !== $first)) {
                $names = array_map(fn (int $line, RegulationRow $row): string => "baris {$line} ({$row->kode})", array_keys($group), $group);
                $problems[] = implode(', ', $names).': kode hanya berbeda huruf besar dan kecil';
            }
        }

        return $problems;
    }

    /**
     * @param  array<int, RegulationRow>  $rows
     * @param  callable(RegulationRow): string  $key
     * @return array<non-empty-array<int, RegulationRow>> Nomor baris tetap menjadi key di tiap kelompok.
     */
    private function groupBy(array $rows, callable $key): array
    {
        $groups = [];

        foreach ($rows as $line => $row) {
            $groups[$key($row)][$line] = $row;
        }

        return $groups;
    }
}
