<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Exceptions;

use RuntimeException;

/** Kontrak ditolak, jadi tidak ada yang tersimpan. Pesannya boleh ditampilkan ke pengguna, tanpa data pribadi. Internal modul Contracts. */
final class ContractRejected extends RuntimeException {}
