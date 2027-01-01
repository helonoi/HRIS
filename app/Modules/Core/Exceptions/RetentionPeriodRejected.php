<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/** Masa simpan ditolak, jadi tidak ada yang tercatat. Pesannya boleh ditampilkan ke pengguna. Internal modul Core. */
final class RetentionPeriodRejected extends RuntimeException {}
