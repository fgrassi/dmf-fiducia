<?php

namespace App\Filament\Resources\CotacoesXls;

use App\Filament\Resources\CotacoesXls\Pages\ListCotacoesXls;
use App\Filament\Resources\CotacoesXls\Pages\ViewCotacaoXls;
use App\Filament\Resources\CotacoesXls\RelationManagers\FeesRelationManager;
use App\Filament\Resources\CotacoesXls\RelationManagers\RoutesRelationManager;
use App\Models\CotacaoXls;
use App\Models\Pessoa;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** cotacaoXls (legado): o tarifário de importação marítima de um cliente, por armador, exportado em planilha. */
class CotacaoXlsResource extends Resource
{
    protected static ?string $model = CotacaoXls::class;

    protected static ?string $modelLabel = 'Tarifário';

    protected static ?string $pluralModelLabel = 'Tarifários';

    protected static ?string $navigationLabel = 'Tarifário';

    protected static ?string $slug = 'cotacoes/tarifario';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Cotações';

    protected static ?int $navigationSort = 25;

    private const PERIODS = ['hoje' => 'Hoje', 'semana' => 'Esta Semana', 'mes' => 'Este Mês'];

    /** security.yml do módulo (legado): [import, manager], uma ou outra. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['import', 'manager']);
    }

    /** cotacaoXls/show (legado); as observações de cotação do cliente, que o legado abria num aviso, ficam no topo. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                TextEntry::make('cliente.nome')
                    ->label('Cliente'),
                TextEntry::make('referencia')
                    ->label('Referência'),
                TextEntry::make('created_at')
                    ->label('Data')
                    ->date('d/m/Y'),
                TextEntry::make('cliente.obs_cotacao')
                    ->label('Observações do Cliente')
                    ->visible(fn (CotacaoXls $record) => filled($record->cliente?->obs_cotacao))
                    ->color('warning')
                    ->formatStateUsing(fn (string $state) => nl2br(e($state)))
                    ->html()
                    ->columnSpanFull(),
            ]);
    }

    /** cotacaoXls/index (legado), do mais novo para o mais antigo. */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'autor']))
            ->defaultSort('cotacao_xls_id', 'desc')
            ->columns([
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('referencia')
                    ->label('Referência'),
                TextColumn::make('created_at')
                    ->label('Data')
                    ->date('d/m/Y'),
            ])
            ->filters([
                // No legado o "Hoje" compara data e hora com a data e não acha nada; aqui compara o dia.
                SelectFilter::make('exibir')
                    ->label('Exibir')
                    ->options(self::PERIODS)
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'hoje' => $query->whereDate('created_at', today()),
                        'semana' => $query->whereDate('created_at', '>=', today()->startOfWeek()),
                        'mes' => $query->whereDate('created_at', '>=', today()->startOfMonth()),
                        default => $query,
                    }),
                SelectFilter::make('cliente_id')
                    ->label('Cliente')
                    ->relationship('cliente', 'nome', fn (Builder $query) => $query->whereNotNull('nome'))
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RoutesRelationManager::class,
            FeesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCotacoesXls::route('/'),
            'view' => ViewCotacaoXls::route('/{record}'),
        ];
    }

    /** pessoa/ajax: primeiro os nomes que começam com o termo. */
    public static function client(string $name = 'cliente_id'): Select
    {
        return Select::make($name)
            ->label('Cliente')
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->orderByRaw('case when nome like ? then 0 else 1 end', ["{$search}%"])
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'));
    }
}
