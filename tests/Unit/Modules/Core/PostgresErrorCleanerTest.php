<?php

use App\Modules\Core\Encryption\PostgresErrorCleaner;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\LostConnectionDetector;

// Teks yang tidak bisa dipicu di server tes, dalam bentuk PDOException buatan pdo_pgsql.
it('hanya menyisakan teks yang aman', function (string $sqlstate, string $asli, string $hasil, bool $putus = false) {
    $galat = new PDOException("SQLSTATE[{$sqlstate}]: Uji: 7 {$asli}");
    $galat->errorInfo = [$sqlstate, 7, $asli];
    $e = (new PostgresErrorCleaner)->clean($galat);

    expect($e->getMessage())->toBe("SQLSTATE[{$sqlstate}]: Uji: 7 {$hasil}")
        ->and($e->errorInfo)->toBe([$sqlstate, 7, $hasil])
        ->and((new LostConnectionDetector)->causedByLostConnection($e))->toBe($putus)
        ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($e))->toBeFalse();
})->with([
    'pesan diterjemahkan' => ['23505', "FEHLER:  doppelt »uji_unik«\nDETAIL:  Schlüssel »(nik)=(9971\n03)«", 'FEHLER:  doppelt »uji_unik«'],
    'data meniru penanda Laravel' => ['23505', "ERROR:  x\nDETAIL:  Key (a)=(deadlock detected, server closed the connection unexpectedly)", 'ERROR:  x'],
    'putus tanpa SQLSTATE' => ['HY000', "ERROR:  9971\nserver closed the connection unexpectedly", PostgresErrorCleaner::HIDDEN.' (server closed the connection unexpectedly)', true],
    'putus dengan SQLSTATE' => ['57P01', "FATAL:  x\nSSL connection has been closed unexpectedly", 'FATAL:  x (server closed the connection unexpectedly)', true],
    'trigger sendiri' => ['P0001', "ERROR:  audits hanya bisa ditambah, UPDATE ditolak\nCONTEXT:  PL/pgSQL function a() line 3 at RAISE", 'ERROR:  audits hanya bisa ditambah, UPDATE ditolak'],
    'mirip trigger sendiri' => ['P0001', "ERROR:  audits hanya bisa ditambah, 9971 ditolak\nCONTEXT:  PL/pgSQL function a() line 3 at RAISE", PostgresErrorCleaner::HIDDEN],
    'tidak bisa tersambung' => ['08006', 'failed: Connection refused', 'failed: Connection refused', true],
    ...array_map(fn (string $sqlstate) => [$sqlstate, 'ERROR:  9971', PostgresErrorCleaner::HIDDEN], ['22001', '42601', '0A000', 'XX000', 'HY000', 'ZZ999']),
]);

it('tidak mengubah exception yang bukan dari server', function (Exception $e) {
    expect((new PostgresErrorCleaner)->clean($e))->toBe($e);
})->with([new RuntimeException('uji'), new PDOException('There is no active transaction')]);
