<?php

namespace App\Filament\Resources\CotacoesImpoAereo;

use App\Actions\CotacaoImpo\QuotationWarnings;
use App\Filament\Resources\CotacoesImpo\Schemas\CotacaoImpoForm;
use App\Filament\Resources\CotacoesImpoAereo\Pages\CreateCotacaoImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\Pages\EditCotacaoImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\Pages\ListCotacoesImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Embarques\Schemas\EmbarqueForm;
use App\Filament\Support\DecimalInput;
use App\Models\CotacaoImpoAereo;
use App\Models\Pessoa;
use App\Models\Porto;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/** cotacaoImpoAereo (legado): cotações de importação aérea. */
class CotacaoImpoAereoResource extends Resource
{
    protected static ?string $model = CotacaoImpoAereo::class;

    protected static ?string $modelLabel = 'Cotação de Importação Aérea';

    protected static ?string $pluralModelLabel = 'Cotações de Importação Aérea';

    protected static ?string $navigationLabel = 'Lista de Cotações (IMPO AIR)';

    protected static ?string $slug = 'cotacoes/importacao-aerea';

    protected static ?string $recordTitleAttribute = 'referencia';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Cotações';

    protected static ?int $navigationSort = 23;

    private const PERIODS = ['hoje' => 'Hoje', 'semana' => 'Esta Semana', 'mes' => 'Este Mês'];

    private const YES_NO = ['s' => 'SIM', 'n' => 'NÃO'];

    /** security.yml do módulo (legado): [import, manager], uma ou outra. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['import', 'manager']);
    }

    /** cotacaoImpoAereo/index (legado). */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Cotação')
                    ->columns(3)
                    ->schema([
                        self::client(),
                        self::seller(),
                        TextInput::make('fatura')
                            ->label('Ref. Cliente')
                            ->maxLength(255),
                        Select::make('cia_aerea_id')
                            ->label('Cia Aérea')
                            ->required()
                            ->searchable()
                            ->options(fn () => DB::table('cia_aerea')->whereNotNull('name')->orderBy('name')->pluck('name', 'id')),
                        self::agent(),
                        Select::make('incoterm_id')
                            ->label('Incoterm')
                            ->required()
                            ->options(fn () => DB::table('incoterm')->orderBy('nome')->pluck('nome', 'incoterm_id')),
                    ]),
                Section::make('Rota e carga')
                    ->columns(3)
                    ->schema([
                        self::airport('porto_origem_id', 'Aeroporto Origem'),
                        self::airport('porto_destino_id', 'Aeroporto Destino'),
                        TextInput::make('rota')
                            ->label('Rota')
                            ->maxLength(255),
                        TextInput::make('transit_time')
                            ->label('Transit Time')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('frequencia')
                            ->label('Frequência')
                            ->required()
                            ->maxLength(255),
                        DatePicker::make('validade')
                            ->label('Validade')
                            ->required(),
                        self::measure('peso', 'Peso (kg)'),
                        self::measure('volume', 'Volume (m³)'),
                        Text::make(fn (Get $get) => 'Fator: '.number_format(CotacaoImpoAereo::weightFactor(DecimalInput::toFloat($get('peso')), DecimalInput::toFloat($get('volume'))), 3, ',', '.')),
                        Select::make('mostra_somatorio_iof')
                            ->label('Mostrar somatório IOF')
                            ->options(self::YES_NO)
                            ->default('s')
                            ->required()
                            ->selectablePlaceholder(false),
                        Textarea::make('observacao')
                            ->label('Observação')
                            ->rows(4)
                            ->maxLength(65000)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /** cotacaoImpoAereo/list (legado), da mais nova para a mais antiga. */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'ciaAerea', 'portoOrigem', 'portoDestino']))
            ->defaultSort('cotacao_impo_aereo_id', 'desc')
            ->columns([
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('referencia')
                    ->label('Referência')
                    ->searchable(),
                TextColumn::make('ciaAerea.name')
                    ->label('Cia Aérea')
                    ->wrap(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem')
                    ->wrap(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino')
                    ->wrap(),
                TextColumn::make('rota')
                    ->label('Rota')
                    ->wrap(),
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
                self::relationFilter('pessoa_id', 'Cliente', 'cliente', 'nome'),
                self::relationFilter('cia_aerea_id', 'Cia Aérea', 'ciaAerea', 'name'),
                self::relationFilter('porto_origem_id', 'Origem', 'portoOrigem', 'nome'),
                self::relationFilter('porto_destino_id', 'Destino', 'portoDestino', 'nome'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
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
            'index' => ListCotacoesImpoAereo::route('/'),
            'create' => CreateCotacaoImpoAereo::route('/nova'),
            'edit' => EditCotacaoImpoAereo::route('/{record}/editar'),
        ];
    }

    /** mostraInfo e verificaRestricoesPessoa (legado): a blacklist, as restrições e a observação de cotação do cliente. */
    private static function client(): Select
    {
        return Select::make('pessoa_id')
            ->label('Cliente')
            ->required()
            ->searchable()
            ->live()
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->orderByRaw('case when nome like ? then 0 else 1 end', ["{$search}%"])
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
            ->helperText(fn ($state) => CotacaoImpoForm::lines($state ? app(QuotationWarnings::class)->client((int) $state) : []));
    }

    /** A cotação antiga pode ter um vendedor que já saiu da lista; ele continua nela. */
    private static function seller(): Select
    {
        return Select::make('vendedor_id')
            ->label('Vendedor')
            ->required()
            ->searchable()
            ->options(fn (?CotacaoImpoAereo $record) => DB::table('vendedor')
                ->where(fn (QueryBuilder $q) => $q
                    ->where(fn (QueryBuilder $active) => $active->whereNull('deleted_at')->whereNotIn('vendedor_id', EmbarqueForm::HIDDEN_SELLERS))
                    ->orWhere('vendedor_id', $record?->vendedor_id))
                ->orderBy('nome')
                ->pluck('nome', 'vendedor_id'));
    }

    /** agente/ajax (legado): empresas do tipo agente com algum país sem restrição. */
    private static function agent(): Select
    {
        return Select::make('agente_id')
            ->label('Agente')
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->whereExists(fn (QueryBuilder $q) => $q->from('pessoa_tipo_pessoa as t')->whereColumn('t.pessoa_id', 'pessoa.pessoa_id')->where('t.tipo_pessoa_id', 1))
                ->whereExists(fn (QueryBuilder $q) => $q->from('agente_pais as a')->whereColumn('a.agente_id', 'pessoa.pessoa_id')->where('a.restricao', 0))
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'));
    }

    /** porto/ajaxAeroporto (legado): aeroportos pelo começo do nome ou pelo UN/LOCODE. */
    private static function airport(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->required()
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Porto::query()
                ->where('tipo', 'a')
                ->where(fn ($q) => $q->where('nome', 'like', "{$search}%")->orWhere('uncode', $search))
                ->orderBy('nome')
                ->limit(30)
                ->get()
                ->mapWithKeys(fn (Porto $port) => [$port->getKey() => "{$port->nome} ({$port->uncode})"]))
            ->getOptionLabelUsing(fn ($value) => Porto::find($value)?->label);
    }

    private static function measure(string $name, string $label): TextInput
    {
        return DecimalInput::make($name)
            ->label($label)
            ->minValue(0)
            ->maxValue(99999999)
            ->live(onBlur: true);
    }

    /** Há cadastros sem nome, que não podem virar opção. */
    private static function relationFilter(string $column, string $label, string $relationship, string $title): SelectFilter
    {
        return SelectFilter::make($column)
            ->label($label)
            ->relationship($relationship, $title, fn (Builder $query) => $query->whereNotNull($title))
            ->searchable();
    }
}
