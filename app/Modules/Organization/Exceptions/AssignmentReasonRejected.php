<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Alasan perubahan tidak bisa dinonaktifkan atau dihapus. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class AssignmentReasonRejected extends RuntimeException {}
