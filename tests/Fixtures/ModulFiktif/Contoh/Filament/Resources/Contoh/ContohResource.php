<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh\Pages\ListContoh;
use Tests\Fixtures\ModulFiktif\Contoh\Models\Contoh;

final class ContohResource extends Resource
{
    protected static ?string $model = Contoh::class;

    protected static ?string $slug = 'contoh';

    protected static ?string $navigationLabel = 'Daftar contoh fiktif';

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('nama')]);
    }

    public static function getPages(): array
    {
        return ['index' => ListContoh::route('/')];
    }
}
