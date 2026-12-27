<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SensitiveParameter;

/**
 * Enkripsi nilai pendek seperti NIK, dan blind index untuk mencarinya persis. Internal modul Core.
 *
 * Sengaja tanpa properti: dump() juga menelusuri properti privat, jadi kunci dibaca setiap kali dipakai.
 * Setiap method melempar PiiKeyRejected bila ada kunci yang salah, dan decrypt() melempar
 * PiiDecryptionFailed bila nilainya tidak bisa dibuka.
 */
final class PiiCipher
{
    private const string CIPHER = 'aes-256-cbc';

    public function encrypt(#[SensitiveParameter] string $value): string
    {
        return new Encrypter(PiiKeys::load()['current'], self::CIPHER)->encryptString($value);
    }

    /** $payload ikut dirahasiakan, karena bisa berisi nilai yang ternyata belum terenkripsi. */
    public function decrypt(#[SensitiveParameter] string $payload): string
    {
        $keys = PiiKeys::load();

        if (! self::isCiphertext($payload)) {
            throw new PiiDecryptionFailed('bentuknya bukan hasil enkripsi yang utuh');
        }

        try {
            return new Encrypter($keys['current'], self::CIPHER)->previousKeys($keys['previous'])->decryptString($payload);
        } catch (DecryptException) {
            throw new PiiDecryptionFailed('isinya berubah, atau kuncinya tidak ada di PII_KEY maupun PII_PREVIOUS_KEYS');
        }
    }

    /** Apakah $payload terbuka tanpa kunci lama. Yang rusak juga false, jadi pastikan dulu decrypt() berhasil. */
    public function usesCurrentKey(#[SensitiveParameter] string $payload): bool
    {
        try {
            new Encrypter(PiiKeys::load()['current'], self::CIPHER)->decryptString($payload);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /** Hex 64 karakter, berbeda per $type. Rumusnya tidak boleh berubah selama ada index yang tersimpan. */
    public function blindIndex(string $type, #[SensitiveParameter] string $value): string
    {
        // Kunci tersendiri per jenis. Menyambung teksnya membuat "a" + "bc" sama dengan "ab" + "c".
        $typeKey = hash_hmac('sha256', $type, PiiKeys::load()['index'], true);

        return hash_hmac('sha256', $value, $typeKey);
    }

    public static function isBlindIndex(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
    }

    /**
     * Hanya bentuknya, tanpa membuka isinya. MAC milik Encrypter hanya melindungi iv dan value. Bit sisa
     * base64 dan nama kunci "tag" bisa berubah tanpa ditolak, jadi payload disusun ulang dan harus persis sama.
     */
    public static function isCiphertext(#[SensitiveParameter] mixed $payload): bool
    {
        if (! is_string($payload)) {
            return false;
        }

        $fields = json_decode((string) base64_decode($payload, true), true);

        return is_array($fields)
            && array_keys($fields) === ['iv', 'value', 'mac', 'tag']
            && base64_encode((string) json_encode($fields, JSON_UNESCAPED_SLASHES)) === $payload;
    }
}
