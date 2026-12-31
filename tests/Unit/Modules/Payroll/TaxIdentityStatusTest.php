<?php

use App\Modules\Organization\Contracts\IdentityPresence;
use App\Modules\Payroll\Enums\TaxIdentityStatus;

it('hanya mensyaratkan NIK untuk NIK yang terdaftar, dan NPWP untuk yang memakai NPWP sendiri', function (TaxIdentityStatus $status, ?string $tanpaNik, ?string $tanpaNpwp) {
    $kurang = fn (bool $nik, bool $npwp): ?string => $status->missingNumber(new IdentityPresence(hasNik: $nik, hasNpwp: $npwp));

    expect($kurang(true, true))->toBeNull()
        ->and($kurang(false, true))->toBe($tanpaNik)
        ->and($kurang(true, false))->toBe($tanpaNpwp)
        ->and($kurang(false, false))->toBe($tanpaNik ?? $tanpaNpwp);
})->with([
    [TaxIdentityStatus::RegisteredNik, 'NIK', null],
    [TaxIdentityStatus::OwnNpwp, null, 'NPWP'],
    [TaxIdentityStatus::NoValidIdentity, null, null],
    [TaxIdentityStatus::ForeignTaxSubject, null, null],
    [TaxIdentityStatus::Unchecked, null, null],
]);
