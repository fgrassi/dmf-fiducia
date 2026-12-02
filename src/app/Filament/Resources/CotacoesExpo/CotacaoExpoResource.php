<?php

namespace App\Filament\Resources\CotacoesExpo;

use App\Filament\Resources\CotacoesExpo\Pages\CreateCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\Pages\EditCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\Pages\ListCotacoesExpo;
use App\Filament\Resources\CotacoesExpo\Pages\ViewCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\CotacoesExpo\Schemas\CotacaoExpoForm;
use App\Filament\Resources\CotacoesExpo\Schemas\CotacaoExpoInfolist;
use App\Filament\Resources\CotacoesExpo\Tables\CotacoesExpoTable;
use App\Models\CotacaoExpo;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** cotacaoExpo (legado): cotações de exportação marítima. */
class CotacaoExpoResource extends Resource
{
    protected static ?string $model = CotacaoExpo::class;

    protected static ?string $modelLabel = 'Cotação de Exportação';

    protected static ?string $pluralModelLabel = 'Cotações de Exportação';

    protected static ?string $navigationLabel = 'Lista de Cotações (EXPO)';

    protected static ?string $slug = 'cotacoes/exportacao';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Cotações';

    protected static ?int $navigationSort = 22;

    /** security.yml do módulo (legado): [export, manager], que o sfGuardSecurityUser do legado lê como uma ou outra. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['export', 'manager']);
    }

    public static function form(Schema $schema): Schema
    {
        return CotacaoExpoForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CotacaoExpoInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CotacoesExpoTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCotacoesExpo::route('/'),
            'create' => CreateCotacaoExpo::route('/nova'),
            'view' => ViewCotacaoExpo::route('/{record}'),
            'edit' => EditCotacaoExpo::route('/{record}/editar'),
        ];
    }
}
