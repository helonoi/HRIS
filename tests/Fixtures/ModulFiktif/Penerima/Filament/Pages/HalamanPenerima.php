<?php

namespace Tests\Fixtures\ModulFiktif\Penerima\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Pages\Page;

/** Modul ini sengaja tanpa Filament/Resources/ dan Filament/Widgets/. */
final class HalamanPenerima extends Page
{
    protected static ?string $title = 'Halaman penerima fiktif';

    public static function canAccess(): bool
    {
        return Filament::auth()->check();
    }
}
