<?php

namespace Tests\Fixtures\ModulFiktif\Penerima\Services\Arsip;

use Illuminate\Contracts\Config\Repository;
use Tests\Fixtures\ModulFiktif\Contoh\Services\DataSimpanDasar;

/** Membutuhkan layanan lain lewat constructor, seperti jenis data sungguhan. */
final class ArsipPenerima extends DataSimpanDasar
{
    public function __construct(private readonly Repository $config) {}

    public function type(): string
    {
        return 'uji.arsip';
    }

    public function label(): string
    {
        return "Arsip fiktif {$this->config->get('app.locale')}";
    }

    public function startDescription(): string
    {
        return 'sejak arsip ditutup';
    }
}
