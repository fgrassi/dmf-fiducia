<?php

namespace App\Filament\Resources\Correios;

use App\Filament\Resources\Correios\Pages\ListCorreios;
use App\Filament\Resources\Correios\Pages\ViewCorreio;
use App\Filament\Resources\Correios\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\Correios\Schemas\CorreioInfolist;
use App\Filament\Resources\Correios\Tables\CorreiosTable;
use App\Models\ControleCorreio;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Módulo lancamentoCorreio do legado: envios por Sedex, com a despesa CORREIO rateada entre as reservas do envio. */
class CorreioResource extends Resource
{
    protected static ?string $model = ControleCorreio::class;

    protected static ?string $modelLabel = 'Sedex';

    protected static ?string $pluralModelLabel = 'Lançamento Correio';

    protected static ?string $navigationLabel = 'Lançamento Correio';

    protected static ?string $slug = 'cadastros/lancamento-correio';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 31;

    /** security.yml do módulo (legado): credencial auxiliares. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('auxiliares');
    }

    public static function infolist(Schema $schema): Schema
    {
        return CorreioInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CorreiosTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [BookingsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCorreios::route('/'),
            'view' => ViewCorreio::route('/{record}'),
        ];
    }
}
