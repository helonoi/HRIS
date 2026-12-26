<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Encryption\OtherKeys;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SensitiveParameter;

/**
 * Membungkus kunci tiap berkas dengan FILES_KEY. Kunci di FILES_PREVIOUS_KEYS hanya untuk membuka.
 * Internal modul Core.
 *
 * Config baru dibaca saat dipakai, supaya kunci yang salah tidak menggagalkan bagian lain aplikasi.
 */
final readonly class FileKeys
{
    private const string CIPHER = 'aes-256-cbc';

    private const int KEY_BYTES = 32;

    public function __construct(private Repository $config) {}

    /**
     * @throws FileCipherFailed
     */
    public function wrap(#[SensitiveParameter] string $fileKey): string
    {
        return $this->encrypter()->encryptString($fileKey);
    }

    /**
     * @throws FileCipherFailed
     */
    public function unwrap(#[SensitiveParameter] string $wrappedKey): string
    {
        $encrypter = $this->encrypter();

        try {
            $fileKey = $encrypter->decryptString($wrappedKey);
        } catch (DecryptException) {
            throw new FileCipherFailed('kunci berkas rusak, atau dibungkus dengan kunci yang tidak ada di FILES_KEY dan FILES_PREVIOUS_KEYS');
        }

        if (strlen($fileKey) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new FileCipherFailed('kunci berkas salah panjang');
        }

        return $fileKey;
    }

    /**
     * @return ?string Kunci yang sama, dibungkus dengan FILES_KEY yang sekarang, atau null bila sudah begitu.
     *
     * @throws FileCipherFailed
     */
    public function rewrap(#[SensitiveParameter] string $wrappedKey): ?string
    {
        $fileKey = $this->unwrap($wrappedKey);
        $current = new Encrypter($this->encrypter()->getKey(), self::CIPHER);

        try {
            $current->decryptString($wrappedKey);

            return null;
        } catch (DecryptException) {
            return $current->encryptString($fileKey);
        }
    }

    /**
     * Memeriksa FILES_KEY dan FILES_PREVIOUS_KEYS tanpa memakainya.
     *
     * @throws FileCipherFailed
     */
    public function check(): void
    {
        $this->encrypter();
    }

    private function encrypter(): Encrypter
    {
        $keys = ['FILES_KEY' => $this->parse('FILES_KEY', $this->read('key'))];
        $previous = $this->read('previous_keys');

        // Bukan array_map(), karena semua kunci lama akan ikut di stack trace sebagai argumennya.
        foreach ($previous === '' ? [] : explode(',', $previous) as $position => $key) {
            $keys['FILES_PREVIOUS_KEYS urutan ke-'.($position + 1)] = $this->parse('FILES_PREVIOUS_KEYS', $key);
        }

        // Kunci lama yang sama dengan FILES_KEY dibiarkan, karena tidak berbahaya.
        $others = OtherKeys::load($this->config, 'FILES_');

        foreach ($keys as $name => $key) {
            $same = array_search($key, $others, true);

            if ($same !== false) {
                throw new FileCipherFailed("{$name} sama dengan {$same}");
            }
        }

        return new Encrypter($keys['FILES_KEY'], self::CIPHER)->previousKeys(array_values(array_slice($keys, 1)));
    }

    private function read(string $name): string
    {
        return (string) $this->config->get("filesystems.encryption.{$name}");
    }

    private function parse(string $variable, #[SensitiveParameter] string $value): string
    {
        $key = (string) base64_decode(substr($value, strlen('base64:')), true);

        // Dibandingkan ulang karena base64_decode() mengabaikan spasi dan padding, juga saat ketat.
        if (strlen($key) !== self::KEY_BYTES || $value !== 'base64:'.base64_encode($key)) {
            throw new FileCipherFailed("{$variable} kosong atau salah bentuk, seharusnya `base64:` diikuti 32 byte dalam base64");
        }

        return $key;
    }
}
