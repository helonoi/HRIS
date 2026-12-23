<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Illuminate\Contracts\Config\Repository;
use SensitiveParameter;

/**
 * Membaca kunci milik kelompok lain, supaya satu kunci tidak dipakai di dua kelompok. Internal modul Core.
 *
 * Dibaca longgar dan tidak pernah melempar exception: kunci kelompok lain yang kosong atau rusak
 * tidak boleh menahan, tetapi yang penulisannya tidak rapi tetap harus dikenali.
 */
final class OtherKeys
{
    private const string PREFIX = 'base64:';

    /** Variabel berakhiran _PREVIOUS_KEYS berisi daftar. */
    private const array CONFIG = [
        'APP_KEY' => 'app.key',
        'APP_PREVIOUS_KEYS' => 'app.previous_keys',
        'PII_KEY' => 'pii.key',
        'PII_PREVIOUS_KEYS' => 'pii.previous_keys',
        'PII_INDEX_KEY' => 'pii.index_key',
        'FILES_KEY' => 'filesystems.encryption.key',
        'FILES_PREVIOUS_KEYS' => 'filesystems.encryption.previous_keys',
    ];

    /**
     * @param  'FILES_'|'PII_'  $ownPrefix  Awalan variabel milik pemanggil, yang tidak ikut dibaca.
     * @return array<string, string> Nama variabel, lalu byte kuncinya. Yang bukan 32 byte berarti rusak.
     */
    public static function load(Repository $config, string $ownPrefix): array
    {
        $keys = [];

        foreach (self::CONFIG as $variable => $path) {
            if (str_starts_with($variable, $ownPrefix)) {
                continue;
            }

            $value = $config->get($path);

            if (! str_ends_with($variable, '_PREVIOUS_KEYS')) {
                $keys[$variable] = self::bytes($value);

                continue;
            }

            foreach (is_array($value) ? array_values($value) : explode(',', (string) $value) as $position => $text) {
                $keys["{$variable} urutan ke-".($position + 1)] = self::bytes($text);
            }
        }

        return $keys;
    }

    private static function bytes(#[SensitiveParameter] mixed $text): string
    {
        $text = is_string($text) ? $text : '';
        $trimmed = trim($text);

        if (str_starts_with($trimmed, self::PREFIX)) {
            return base64_decode(substr($trimmed, strlen(self::PREFIX)));
        }

        // APP_KEY juga boleh berupa 32 byte mentah, yang ujungnya bisa memang berisi spasi.
        return strlen($text) === 32 ? $text : $trimmed;
    }
}
