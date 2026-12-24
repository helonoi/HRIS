<?php

declare(strict_types=1);

namespace App\Modules\Organization\Actions;

use App\Modules\Organization\Exceptions\NameRejected;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Services\NameCleaner;
use Illuminate\Database\UniqueConstraintViolationException;

/** Menambah departemen, atau mengubahnya bila modelnya diberikan. Internal modul Organization. */
final readonly class SaveDepartment
{
    /** @throws NameRejected Nama ditolak NameCleaner atau sudah dipakai. */
    public function handle(string $name, Department $department = new Department): Department
    {
        $department->name = NameCleaner::clean($name);

        try {
            $department->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Tidak diperiksa sebelum menyimpan, karena orang lain bisa memakai nama itu di antaranya.
            throw $exception->index === 'departments_name_unique'
                ? new NameRejected('Nama departemen ini sudah dipakai.')
                : $exception;
        }

        return $department;
    }
}
