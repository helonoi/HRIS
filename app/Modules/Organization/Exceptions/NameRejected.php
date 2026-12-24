<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Nama data organisasi, misalnya cabang atau departemen, atau nomor induk karyawan ditolak. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class NameRejected extends RuntimeException {}
