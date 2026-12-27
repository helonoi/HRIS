<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Tests\Fixtures\ModulFiktif\Contoh\Models\Contoh;

final class HalamanContoh extends Page
{
    protected static ?string $title = 'Halaman contoh fiktif';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Contoh::class);
    }
}
