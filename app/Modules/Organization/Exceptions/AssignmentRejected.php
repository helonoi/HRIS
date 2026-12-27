<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Perubahan penempatan ditolak. Pesannya boleh ditampilkan ke pengguna, dan tidak pernah memuat nama orang. Internal modul Organization. */
final class AssignmentRejected extends RuntimeException {}
