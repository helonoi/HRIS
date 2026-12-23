<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Nama badan hukum atau cabang ditolak. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class NameRejected extends RuntimeException {}
