<?php

namespace App\Filament\Resources\CotacoesImpo;

use App\Filament\Resources\CotacoesImpo\Pages\CreateCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\Pages\EditCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\Pages\ListCotacoesImpo;
use App\Filament\Resources\CotacoesImpo\Pages\ViewCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\CotacoesImpo\Schemas\CotacaoImpoForm;
use App\Filament\Resources\CotacoesImpo\Schemas\CotacaoImpoInfolist;
use App\Filament\Resources\CotacoesImpo\Tables\CotacoesImpoTable;
use App\Models\CotacaoImpo;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** cotacaoImpo (legado): cotações de importação marítima. O PDF e a duplicação seguem no legado. */
class CotacaoImpoResource extends Resource
{
    protected static ?string $model = CotacaoImpo::class;

    protected static ?string $modelLabel = 'Cotação de Importação';

    protected static ?string $pluralModelLabel = 'Cotações de Importação';

    protected static ?string $navigationLabel = 'Lista de Cotações (IMPO)';

    protected static ?string $slug = 'cotacoes/importacao';

    protected static ?string $recordTitleAttribute = 'referencia';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Cotações';

    protected static ?int $navigationSort = 21;

    /** security.yml do módulo (legado): [import, manager], que o sfGuardSecurityUser do legado lê como uma ou outra. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['import', 'manager']);
    }

    public static function form(Schema $schema): Schema
    {
        return CotacaoImpoForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CotacaoImpoInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CotacoesImpoTable::configure($table);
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
            'index' => ListCotacoesImpo::route('/'),
            'create' => CreateCotacaoImpo::route('/nova'),
            'view' => ViewCotacaoImpo::route('/{record}'),
            'edit' => EditCotacaoImpo::route('/{record}/editar'),
        ];
    }
}
