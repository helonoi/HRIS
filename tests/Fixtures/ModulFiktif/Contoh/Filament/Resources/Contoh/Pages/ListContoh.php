<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh\Pages;

use Filament\Resources\Pages\ListRecords;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh\ContohResource;

final class ListContoh extends ListRecords
{
    protected static string $resource = ContohResource::class;
}
