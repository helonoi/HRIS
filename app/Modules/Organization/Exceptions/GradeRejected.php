<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Golongan, atau perubahan golongan sebuah jabatan, ditolak. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class GradeRejected extends RuntimeException {}
