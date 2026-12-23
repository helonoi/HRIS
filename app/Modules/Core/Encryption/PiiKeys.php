<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use SensitiveParameter;

/**
 * Membaca dan memeriksa semua kunci data pribadi sekaligus. Internal modul Core. Tidak memakai
 * array_map: bila callback-nya melempar exception, jejaknya merekam array kuncinya.
 */
final class PiiKeys
{
    private const string PREFIX = 'base64:';

    /** @return array{current: string, previous: list<string>, index: string} Byte kunci, bukan teksnya. */
    public static function load(): array
    {
        $keys = [
            'PII_KEY' => self::decode('PII_KEY', config('pii.key')),
            'PII_INDEX_KEY' => self::decode('PII_INDEX_KEY', config('pii.index_key')),
        ];
        $list = config('pii.previous_keys') ?? '';

        foreach ($list === '' ? [] : explode(',', (string) $list) as $position => $text) {
            $name = 'PII_PREVIOUS_KEYS urutan ke-'.($position + 1);
            $keys[$name] = self::decode($name, trim($text));
        }

        $seen = [];
        // Kunci aplikasi dibaca longgar seperti di EncryptionServiceProvider, lalu dibandingkan byte-nya.
        foreach ([config('app.key'), ...(array) config('app.previous_keys')] as $position => $text) {
            $name = $position === 0 ? 'APP_KEY' : "APP_PREVIOUS_KEYS urutan ke-{$position}";
            $isEncoded = str_starts_with((string) $text, self::PREFIX);
            $seen[$name] = $isEncoded ? base64_decode(substr($text, strlen(self::PREFIX))) : $text;
        }

        foreach ($keys as $name => $key) {
            $same = array_search($key, $seen, true);

            if ($same !== false) {
                throw new PiiKeyRejected("{$name} sama dengan {$same}");
            }

            $seen[$name] = $key;
        }

        return ['current' => $keys['PII_KEY'], 'previous' => array_values(array_slice($keys, 2)), 'index' => $keys['PII_INDEX_KEY']];
    }

    private static function decode(string $name, #[SensitiveParameter] mixed $text): string
    {
        if ($text === null || $text === '') {
            throw new PiiKeyRejected("{$name} kosong");
        }

        $bytes = is_string($text) ? base64_decode(substr($text, strlen(self::PREFIX)), true) : false;

        // Disusun ulang, karena base64_decode() juga menerima spasi dan padding yang hilang.
        if ($bytes === false || strlen($bytes) !== 32 || self::PREFIX.base64_encode($bytes) !== $text) {
            throw new PiiKeyRejected("{$name} salah bentuk, seharusnya base64: diikuti 32 byte acak");
        }

        return $bytes;
    }
}
