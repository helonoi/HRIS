<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Services;

use App\Modules\Core\Contracts\RetainedData;
use DateTimeInterface;

/** Jenis data fiktif yang tidak pernah punya isi. */
abstract class DataSimpanDasar implements RetainedData
{
    public function startedBefore(DateTimeInterface $date): iterable
    {
        return [];
    }

    public function erase(int $id): void {}

    public function isErased(int $id): bool
    {
        return true;
    }
}
