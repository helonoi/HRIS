<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\RetainedData;
use App\Modules\Core\Exceptions\DuplicateDataType;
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
     * @return array<string, RetainedData> Kuncinya kode jenis data.
     *
     * @throws DuplicateDataType
     * @throws InvalidModule
     */
    public function all(): array
    {
        $types = [];

        foreach ($this->finder->retainedData() as $class) {
            $data = $this->container->make($class);
            $type = $data->type();

            if (isset($types[$type])) {
                throw new DuplicateDataType($type, $types[$type]::class, $class);
            }

            $types[$type] = $data;
        }

        return $types;
    }
}
