<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use Generator;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Mengenkripsi berkas per potongan dengan kunci acak miliknya sendiri (secretstream libsodium).
 * Internal modul Core.
 *
 * Susunan hasilnya: kepala 24 byte, lalu potongan 64 KiB yang masing-masing bertambah 17 byte.
 * Potongan terakhir ditandai sebagai akhir, dan setiap potongan terikat pada uuid berkasnya.
 *
 * Warning PHP diredam dengan @ karena bisa memuat jalur; kegagalannya diperiksa dari nilai balik.
 */
final readonly class FileCipher
{
    private const int CHUNK_BYTES = 64 * 1024;

    private const int SEALED_CHUNK_BYTES = self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    public function __construct(private FileKeys $keys) {}

    /**
     * Keduanya dipakai mulai dari posisinya sekarang, jadi $source harus sudah di awal berkas. Bila
     * gagal, isi $target harus dibuang pemanggil.
     *
     * @param  resource  $source
     * @param  resource  $target
     * @return string Kunci berkas yang sudah dibungkus, untuk disimpan bersama uuid-nya.
     *
     * @throws FileCipherFailed
     */
    public function encrypt($source, $target, #[SensitiveParameter] string $uuid): string
    {
        $uuid = $this->canonicalUuid($uuid);
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        // Dibungkus lebih dulu, supaya FILES_KEY yang salah ketahuan sebelum ada yang ditulis.
        $wrappedKey = $this->keys->wrap($key);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

        $stat = @fstat($source);
        $expected = $stat === false ? 0 : $stat['size'];
        $total = 0;

        $this->write($target, $header);
        $next = $this->read($source, self::CHUNK_BYTES);

        do {
            $chunk = $next;
            $total += strlen($chunk);
            $next = $this->read($source, self::CHUNK_BYTES);

            $this->write($target, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $uuid, $next === ''
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
        } while ($next !== '');

        // Posisi awal yang salah dan galat disk di tengah berkas terlihat seperti berkas yang habis.
        if ($total < $expected) {
            throw new FileCipherFailed('berkas sumber tidak terbaca sampai habis');
        }

        return $wrappedKey;
    }

    /**
     * Seluruh berkas sudah diperiksa saat method ini kembali, sebelum hasilnya diiterasi. $source
     * harus sudah di awal berkas.
     *
     * @param  resource  $source
     * @return Generator<int, string> Isi asli per potongan. Hanya bisa diiterasi sekali.
     *
     * @throws FileCipherFailed
     */
    public function open($source, #[SensitiveParameter] string $wrappedKey, #[SensitiveParameter] string $uuid): Generator
    {
        $uuid = $this->canonicalUuid($uuid);
        $key = $this->keys->unwrap($wrappedKey);

        // Yang diperiksa dan yang diserahkan adalah salinan yang sama, masih terenkripsi, sehingga
        // perubahan pada berkas aslinya di antara keduanya tidak berpengaruh.
        $copy = $this->privateCopy($source);

        foreach ($this->decrypt($copy, $key, $uuid) as $_) {
            // Isinya dibuang; yang dicari hanya exception.
        }

        return $this->decrypt($copy, $key, $uuid);
    }

    /**
     * @param  resource  $sealed
     * @return Generator<int, string>
     */
    private function decrypt($sealed, #[SensitiveParameter] string $key, #[SensitiveParameter] string $uuid): Generator
    {
        rewind($sealed);
        $header = $this->read($sealed, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

        // Kepala yang salah panjang membuat libsodium melempar exception-nya sendiri.
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw $this->damaged();
        }

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);

        do {
            // Bila berkas habis sebelum potongan akhir, yang dibuka di sini string kosong, dan ditolak.
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->read($sealed, self::SEALED_CHUNK_BYTES), $uuid);

            if ($opened === false) {
                throw $this->damaged();
            }

            [$chunk, $tag] = $opened;
            $isFinal = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;

            if ($isFinal && $this->read($sealed, 1) !== '') {
                throw $this->damaged();
            }

            yield $chunk;
        } while (! $isFinal);
    }

    /**
     * @param  resource  $source
     * @return resource Terhapus sendiri setelah tidak dipakai lagi.
     */
    private function privateCopy($source)
    {
        $copy = @tmpfile();

        if ($copy === false) {
            throw new FileCipherFailed('berkas sementara tidak bisa dibuat');
        }

        while (($part = $this->read($source, self::CHUNK_BYTES)) !== '') {
            $this->write($copy, $part);
        }

        return $copy;
    }

    /**
     * fread() boleh mengembalikan kurang dari yang diminta, jadi diulang sampai cukup atau habis.
     *
     * @param  resource  $stream
     */
    private function read($stream, int $length): string
    {
        $data = '';

        while (strlen($data) < $length && ! feof($stream)) {
            $part = @fread($stream, $length - strlen($data));

            // Kosong sebelum akhir berarti alirannya macet, bukan habis.
            if ($part === false || ($part === '' && ! feof($stream))) {
                throw new FileCipherFailed('berkas tidak bisa dibaca');
            }

            $data .= $part;
        }

        return $data;
    }

    /**
     * Hanya untuk data yang sudah terenkripsi, karena $data ikut di stack trace fwrite().
     *
     * @param  resource  $stream
     */
    private function write($stream, string $data): void
    {
        // PHP sendiri mengulang penulisan yang sebagian, jadi hasil yang kurang berarti gagal.
        if (@fwrite($stream, $data) !== strlen($data)) {
            throw new FileCipherFailed('berkas tidak bisa ditulis');
        }
    }

    /** PostgreSQL mengembalikan uuid dalam huruf kecil, apa pun ejaannya saat disimpan. */
    private function canonicalUuid(#[SensitiveParameter] string $uuid): string
    {
        if (! Str::isUuid($uuid)) {
            throw new FileCipherFailed('uuid berkas salah bentuk');
        }

        return strtolower($uuid);
    }

    private function damaged(): FileCipherFailed
    {
        return new FileCipherFailed('berkas rusak, terpotong, atau tidak cocok dengan kunci dan uuid-nya');
    }
}
