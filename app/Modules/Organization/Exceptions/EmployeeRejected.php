<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Nomor induk atau akun login sudah dipakai karyawan lain. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class EmployeeRejected extends RuntimeException {}
