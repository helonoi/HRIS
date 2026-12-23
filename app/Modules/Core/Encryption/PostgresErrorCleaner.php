<?php

declare(strict_types=1);

namespace App\Modules\Core\Encryption;

use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/** Membuang isi baris dari galat PostgreSQL. Dipakai CleanPostgresConnection. */
final class PostgresErrorCleaner
{
    use DetectsLostConnections;

    public const string HIDDEN = 'pesan PostgreSQL disembunyikan karena bisa memuat data';

    /**
     * SQLSTATE yang baris pertamanya hanya memuat nama objek, tipe, atau teks tetap: 08 koneksi, 23 constraint,
     * 25 keadaan transaksi, 40 deadlock, 53 sumber daya, 55 kunci objek, 57 dihentikan operator, HY093 jumlah
     * parameter. Kelas 42 dipilih satu per satu, karena 42601 bisa mengutip isi to_tsquery().
     */
    private const string SAFE = '/^((08|23|25|40|53|55|57)...|42(501|701|703|804|883|P01|P07|P10)|HY093)$/D';

    /** Teks RAISE milik trigger kita sendiri, dicocokkan utuh. RAISE lain teksnya bebas, jadi selalu diganti. */
    private const string OWN_RAISE = '/^\S+\s+(access_logs|audits) hanya bisa ditambah, (UPDATE|DELETE) ditolak$/D';

    /** Galat yang bisa berarti koneksi putus. HY000 dipakai PDO bila server tidak sempat mengirim SQLSTATE. */
    private const string DISCONNECTED = '/^(08...|57P..|25P03|25P04|HY000)$/D';

    public function clean(Throwable $e): Throwable
    {
        // QueryException dibuat dari exception yang sudah bersih. Tanpa errorInfo berarti teks tetap dari PDO
        // sendiri, bukan dari server, misalnya "There is no active transaction".
        if (! $e instanceof PDOException || $e instanceof QueryException || $e instanceof CleanedPdoException || $e->errorInfo === null) {
            return $e;
        }

        $state = (string) $e->errorInfo[0];
        $original = (string) ($e->errorInfo[2] ?? '');

        // Awalan buatan PDO, misalnya "SQLSTATE[23505]: Unique violation: 7 ".
        $prefix = $original !== '' && str_ends_with($e->getMessage(), $original)
            ? substr($e->getMessage(), 0, -strlen($original))
            : "SQLSTATE[{$state}]: ";

        // Baris lain dibuang menurut letaknya, bukan menurut kata DETAIL, yang bisa diterjemahkan server.
        $first = explode("\n", $original, 2)[0];

        // RAISE boleh memakai SQLSTATE apa pun, termasuk yang aman. Asalnya terlihat di baris CONTEXT.
        $safe = $first !== '' && (preg_match('~PL/pgSQL.*RAISE~', $original) === 1
            ? preg_match(self::OWN_RAISE, $first) === 1
            : preg_match(self::SAFE, $state) === 1);
        $text = $safe ? $first : self::HIDDEN;

        // Laravel menyambung ulang berdasarkan teks, dan teksnya bisa ada di baris yang baru dibuang.
        if (preg_match(self::DISCONNECTED, $state) === 1 && $this->causedByLostConnection($e)
            && ! $this->causedByLostConnection(new PDOException($prefix.$text))) {
            $text .= ' (server closed the connection unexpectedly)';
        }

        // Kolom hanya dibaca dari awal baris kedua. Pola Laravel mencari di seluruh pesan, sehingga nilai berisi
        // "Key (x)=" bisa terbaca sebagai nama kolom.
        $found = $safe && $state === '23505' && preg_match('/^.*\n\S+\s+Key \(([^()]+)\)=/', $original, $match) === 1;

        return new CleanedPdoException($prefix.$text, $e->getCode(), [$state, $e->errorInfo[1] ?? null, $text],
            $found ? array_map(trim(...), explode(',', $match[1])) : []);
    }
}
