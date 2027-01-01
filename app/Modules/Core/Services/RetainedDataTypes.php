<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RetainedData;
use App\Modules\Core\Contracts\RetentionType;
use App\Modules\Core\Exceptions\DuplicateDataType;
use App\Modules\Core\Exceptions\InvalidDataType;
use App\Modules\Core\Modules\InvalidModule;
use App\Modules\Core\Modules\ModuleFinder;
use Illuminate\Contracts\Container\Container;

/** Semua jenis data yang punya masa simpan, dari semua modul. Internal modul Core. */
final readonly class RetainedDataTypes
{
    public function __construct(private ModuleFinder $finder, private Container $container) {}

    /**
     * Folder modul dipindai setiap kali dipanggil.
     *
     * @return array<string, RetentionType> Kuncinya kode jenis data.
     *
     * @throws DuplicateDataType
     * @throws InvalidDataType
     * @throws InvalidModule
     */
    public function all(): array
    {
        $types = [];

        foreach ($this->finder->retentionTypes() as $class) {
            $data = $this->container->make($class);
            $type = $data->type();
            $problem = $this->problem($data);

            if ($problem !== null) {
                throw new InvalidDataType($class, $problem);
            }

            if (isset($types[$type])) {
                throw new DuplicateDataType($type, $types[$type]::class, $class);
            }

            $types[$type] = $data;
        }

        return $types;
    }

    private function problem(RetentionType $data): ?string
    {
        return match (true) {
            // Interface lain yang menyebut cara menghapus ditambahkan di sini.
            ! $data instanceof RetainedData => 'hanya memakai RetentionType, jadi tidak ada yang menghapus datanya. Pakai RetainedData',
            blank($data->type()) => 'belum menyebut kodenya',
            blank($data->label()) => 'belum menyebut namanya',
            blank($data->startDescription()) => 'belum menyebut sejak kapan masa simpannya dihitung',
            default => null,
        };
    }
}
