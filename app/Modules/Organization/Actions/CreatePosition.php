<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\MasterDataRejected;
use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Menambah jabatan bersama golongan pertamanya. Database menolak jabatan tanpa golongan. Internal modul Organization. */
final readonly class CreatePosition
{
    public function __construct(private SavePosition $savePosition, private SetPositionGrade $setPositionGrade) {}

    /**
     * @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai.
     * @throws MasterDataRejected Golongannya nonaktif.
     * @throws InvalidArgumentException Tanggal membawa jam selain 00:00:00.
     */
    public function handle(string $name, JobGrade $grade, DateTimeInterface $effectiveFrom): Position
    {
        return DB::transaction(function () use ($name, $grade, $effectiveFrom): Position {
            $position = $this->savePosition->handle($name, new Position);
            $this->setPositionGrade->handle($position, $grade, $effectiveFrom);

            return $position;
        });
    }
}
