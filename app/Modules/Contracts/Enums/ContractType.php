<?php

declare(strict_types=1);

namespace App\Modules\Contracts\Enums;

/** Jenis kontrak kerja. Nilainya disimpan di `employment_contracts.type` dan dijaga CHECK di database. */
enum ContractType: string
{
    /** PKWT: wajib punya tanggal berakhir, dan tidak boleh punya masa percobaan. */
    case FixedTerm = 'pkwt';

    /** PKWTT: tidak punya tanggal berakhir, dan boleh punya masa percobaan. */
    case Permanent = 'pkwtt';
}
