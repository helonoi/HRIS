<?php

declare(strict_types=1);

namespace App\Modules\Organization\Exceptions;

use RuntimeException;

/** Data induk tidak bisa dihapus, dinonaktifkan, diaktifkan, atau dipilih. Pesannya boleh ditampilkan ke pengguna. Internal modul Organization. */
final class MasterDataRejected extends RuntimeException {}
