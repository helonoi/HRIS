<?php

declare(strict_types=1);

namespace App\Modules\Core\Exceptions;

use RuntimeException;

/** File parameter regulasi ditolak. Memuat semua masalahnya sekaligus. Internal modul Core. */
final class InvalidRegulationFile extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(
            'File parameter regulasi ditolak, '.count($problems)." masalah:\n- ".implode("\n- ", $problems),
        );
    }
}
