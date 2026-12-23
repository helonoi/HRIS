<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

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

    private function encrypter(): Encrypter
    {
        $encrypter = new Encrypter($this->parse('FILES_KEY', $this->read('key')), self::CIPHER);
        $previous = $this->read('previous_keys');
        $previousKeys = [];

        // Bukan array_map(), karena semua kunci lama akan ikut di stack trace sebagai argumennya.
        foreach ($previous === '' ? [] : explode(',', $previous) as $key) {
            $previousKeys[] = $this->parse('FILES_PREVIOUS_KEYS', $key);
        }

        return $encrypter->previousKeys($previousKeys);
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
