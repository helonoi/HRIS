<?php

use App\Modules\Organization\Contracts\BranchTimeZone;

it('memberi label yang cocok dengan selisih jamnya dari UTC', function () {
    $isi = array_map(fn (BranchTimeZone $zona): array => [
        $zona->value, $zona->label(), (new DateTimeImmutable('2027-01-15', new DateTimeZone($zona->value)))->format('P'),
    ], BranchTimeZone::cases());

    expect($isi)->toBe([
        ['Asia/Jakarta', 'WIB', '+07:00'],
        ['Asia/Makassar', 'WITA', '+08:00'],
        ['Asia/Jayapura', 'WIT', '+09:00'],
    ]);
});
