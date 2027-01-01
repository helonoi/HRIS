<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Actions;

use App\Modules\Contracts\Exceptions\ContractRejected;
use App\Modules\Contracts\Models\EmploymentContract;
use App\Modules\Contracts\Services\ContractChange;
use Illuminate\Support\Facades\DB;

/**
 * Membatalkan kontrak yang salah input, supaya bisa dicatat ulang di tanggal yang sama. Hanya bisa satu kali, dan barisnya
 * tetap tersimpan. Siapa yang membatalkan tercatat di riwayat perubahan. Hak aksesnya diperiksa pemanggil. Internal modul Contracts.
 */
final readonly class VoidEmploymentContract
{
    /** @throws ContractRejected Kontraknya sudah dibatalkan. */
    public function handle(EmploymentContract $contract): void
    {
        DB::transaction(fn (): bool => ContractChange::reread($contract)->forceFill(['voided_at' => now()])->save());
    }
}
