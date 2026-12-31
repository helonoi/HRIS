<?php

declare(strict_types=1);

namespace App\Modules\Organization\Events;

use DateTimeImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Penempatan seorang karyawan ditambah, dikoreksi, atau dibatalkan. Dikirim sesudah transaksi terluar selesai, dan tidak
 * dikirim bila transaksi itu batal. Sengaja hanya id dan tanggal; isinya dibaca lewat EmployeeAssignments.
 */
final readonly class AssignmentChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  DateTimeImmutable  $effectiveFrom  Hari pertama yang penempatannya bisa berbeda, berjam 00:00:00. Bila
     *                                            koreksi memindahkan tanggal, ini yang lebih awal dari keduanya.
     */
    public function __construct(public int $employeeId, public DateTimeImmutable $effectiveFrom) {}
}
