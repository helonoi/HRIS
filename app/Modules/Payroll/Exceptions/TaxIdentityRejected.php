<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Exceptions;

use RuntimeException;

/** Catatan status identitas pajak ditolak. Pesannya boleh ditampilkan ke pengguna, tanpa nomor atau nama orang. Internal modul Payroll. */
final class TaxIdentityRejected extends RuntimeException {}
