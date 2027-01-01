<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Services;

final class CatatanContoh extends DataSimpanDasar
{
    public function type(): string
    {
        return 'uji.catatan';
    }

    public function label(): string
    {
        return 'Catatan fiktif';
    }

    public function startDescription(): string
    {
        return 'sejak catatan dibuat';
    }
}
