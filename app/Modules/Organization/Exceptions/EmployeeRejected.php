<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/**
 * Nomor induk, akun login, atau nomor identitas sudah dipakai karyawan lain, data identitasnya salah
 * format atau belum lengkap, NPWP-nya sama dengan NIK-nya, atau nomor induknya tampak seperti NIK. Pesannya
 * boleh ditampilkan ke pengguna.
 * Internal modul Organization.
 */
final class EmployeeRejected extends RuntimeException {}
