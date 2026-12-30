<?php

namespace App\Filament\Resources\CotacoesSeguro;

use App\Actions\Booking\Creation\BookingParties;
use App\Actions\CotacaoSeguro\InsuranceCalculator;
use App\Filament\Resources\CotacoesImpo\Schemas\CotacaoImpoForm;
use App\Filament\Resources\CotacoesSeguro\Pages\CreateCotacaoSeguro;
use App\Filament\Resources\CotacoesSeguro\Pages\EditCotacaoSeguro;
use App\Filament\Resources\CotacoesSeguro\Pages\ListCotacoesSeguro;
use App\Filament\Resources\Embarques\Schemas\EmbarqueForm;
use App\Filament\Support\DecimalInput;
use App\Models\CmnCurrency;
use App\Models\CotacaoSeguro;
use App\Models\Pessoa;
use App\Models\Porto;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/** cotacaoSeguro (legado): cotações de seguro de transporte internacional. */
class CotacaoSeguroResource extends Resource
{
    protected static ?string $model = CotacaoSeguro::class;

    protected static ?string $modelLabel = 'Cotação de Seguro';

    protected static ?string $pluralModelLabel = 'Cotações de Seguro';

    protected static ?string $navigationLabel = 'Lista de Cotações Seguro (IMPO)';

    protected static ?string $slug = 'cotacoes/seguro';

    protected static ?string $recordTitleAttribute = 'referencia';

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Reserva';

    protected static ?string $navigationParentItem = 'Cotações';

    protected static ?int $navigationSort = 24;

    private const PERIODS = ['hoje' => 'Hoje', 'semana' => 'Esta Semana', 'mes' => 'Este Mês'];

    /** security.yml do módulo (legado): [import, manager], uma ou outra. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['import', 'manager']);
    }

    /** cotacaoSeguro/index (legado): os dados do embarque à esquerda e os valores à direita. */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'lg' => 2])
            ->components([
                Section::make('Cotação')
                    ->columns(2)
                    ->schema([
                        TextInput::make('referencia')
                            ->label('Referência')
                            ->disabled()
                            ->dehydrated(false)
                            ->visibleOn('edit'),
                        self::seller(),
                        self::client(),
                        Select::make('garantia')
                            ->label('Garantia')
                            ->options(CotacaoSeguro::GUARANTEES),
                        Select::make('tipo_transporte')
                            ->label('Tipo de Transporte')
                            ->options(CotacaoSeguro::TRANSPORTS)
                            ->default('m')
                            ->selectablePlaceholder(false),
                        TextInput::make('mercadoria')
                            ->label('Mercadoria')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        self::port('porto_origem_id', 'Origem'),
                        self::port('porto_destino_id', 'Destino'),
                        Textarea::make('observacao')
                            ->label('Observações')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make('Valores')
                    ->key('valores')
                    ->columns(2)
                    ->headerActions([
                        self::calculator(),
                    ])
                    ->schema([
                        Select::make('moeda_id')
                            ->label('Moeda')
                            ->required()
                            ->options(fn () => CmnCurrency::orderBy('name')->pluck('symbol', 'id')),
                        self::money('valor_fob', 'Valor FOB')
                            ->required(),
                        self::money('valor_frete', 'Valor do Frete')
                            ->required(),
                        self::money('despesas', 'Despesas (10%)')
                            ->required(),
                        self::money('cobertura', 'Cobertura de Guerra e Greve'),
                        self::money('cobertura_despesa', 'Cobertura de Guerra e Greve + 10% de despesas'),
                        self::money('franquia', 'Franquia (%)'),
                        self::money('custo_seguro', 'Custo do Seguro')
                            ->readOnly()
                            ->helperText('Vem da calculadora.'),
                    ]),
            ]);
    }

    /** cotacaoSeguro/list (legado), da mais nova para a mais antiga. */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'portoOrigem', 'portoDestino']))
            ->defaultSort('cotacao_seguro_id', 'desc')
            ->columns([
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('referencia')
                    ->label('Referência')
                    ->searchable(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem')
                    ->wrap(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino')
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
                self::relationFilter('pessoa_id', 'Cliente', 'cliente'),
                self::relationFilter('porto_origem_id', 'Origem', 'portoOrigem'),
                self::relationFilter('porto_destino_id', 'Destino', 'portoDestino'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCotacoesSeguro::route('/'),
            'create' => CreateCotacaoSeguro::route('/nova'),
            'edit' => EditCotacaoSeguro::route('/{record}/editar'),
        ];
    }

    /**
     * A calculadora do legado: aplica FOB, frete e despesas, a venda na cobertura (com as despesas incluídas, na cobertura com
     * despesas) e o custo no custo do seguro. Por correção, FOB e frete não são trocados (o legado os invertia).
     */
    private static function calculator(): Action
    {
        $result = fn (callable $get) => app(InsuranceCalculator::class)(
            DecimalInput::toFloat($get('fob')),
            DecimalInput::toFloat($get('frete')),
            (bool) $get('incluir_despesas'),
            DecimalInput::toFloat($get('custo_pct')),
            DecimalInput::toFloat($get('venda_pct')),
            DecimalInput::toFloat($get('profit_minimo')),
        );

        return Action::make('calculadora')
            ->label('Calculadora de Seguro')
            ->icon('heroicon-o-calculator')
            ->color('gray')
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Aplicar')
            ->fillForm(fn (Get $get) => [
                'fob' => DecimalInput::parse($get('valor_fob')),
                'frete' => DecimalInput::parse($get('valor_frete')),
                'custo_pct' => InsuranceCalculator::COST_RATE,
                'venda_pct' => InsuranceCalculator::SALE_RATE,
                'profit_minimo' => InsuranceCalculator::MIN_PROFIT,
                'incluir_despesas' => true,
            ])
            ->schema([
                self::money('fob', 'Valor FOB')
                    ->required()
                    ->live(onBlur: true),
                self::money('frete', 'Valor do Frete')
                    ->required()
                    ->live(onBlur: true),
                self::money('custo_pct', '% Custo')
                    ->required()
                    ->live(onBlur: true),
                self::money('venda_pct', '% Venda')
                    ->required()
                    ->live(onBlur: true),
                self::money('profit_minimo', 'Profit mínimo')
                    ->required()
                    ->live(onBlur: true),
                Toggle::make('incluir_despesas')
                    ->label('Incluir despesas no cálculo')
                    ->live(),
                Text::make(function (Get $get) use ($result) {
                    $values = $result($get);
                    $format = fn (float $value) => number_format($value, 2, ',', '.');

                    return "Despesas: {$format($values['despesas'])} · Custo: {$format($values['custo'])} · Venda: {$format($values['venda'])}";
                }),
            ])
            ->action(function (array $data, Set $set) use ($result) {
                $values = $result(fn (string $key) => $data[$key] ?? null);
                $set('valor_fob', DecimalInput::format($data['fob']));
                $set('valor_frete', DecimalInput::format($data['frete']));
                $set('despesas', DecimalInput::format($values['despesas']));
                $set('cobertura', $data['incluir_despesas'] ? null : DecimalInput::format($values['venda']));
                $set('cobertura_despesa', $data['incluir_despesas'] ? DecimalInput::format($values['venda']) : null);
                $set('custo_seguro', DecimalInput::format($values['custo']));
            });
    }

    /** O aviso de blacklist e de restrições ao escolher o cliente. */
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
            ->helperText(fn ($state) => CotacaoImpoForm::lines($state ? app(BookingParties::class)->warnings((int) $state, false, false) : []));
    }

    /** A cotação antiga pode ter um vendedor que já saiu da lista; ele continua nela. */
    private static function seller(): Select
    {
        return Select::make('vendedor_id')
            ->label('Vendedor')
            ->required()
            ->searchable()
            ->options(fn (?CotacaoSeguro $record) => DB::table('vendedor')
                ->where(fn (QueryBuilder $q) => $q
                    ->where(fn (QueryBuilder $active) => $active->whereNull('deleted_at')->whereNotIn('vendedor_id', EmbarqueForm::HIDDEN_SELLERS))
                    ->orWhere('vendedor_id', $record?->vendedor_id))
                ->orderBy('nome')
                ->pluck('nome', 'vendedor_id'));
    }

    /** localidade/ajax (legado): qualquer porto, pelo começo do nome ou pelo UN/LOCODE. */
    private static function port(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->required()
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Porto::query()
                ->where(fn ($q) => $q->where('nome', 'like', "{$search}%")->orWhere('uncode', $search))
                ->orderBy('nome')
                ->limit(30)
                ->get()
                ->mapWithKeys(fn (Porto $port) => [$port->getKey() => "{$port->nome} ({$port->uncode})"]))
            ->getOptionLabelUsing(fn ($value) => Porto::find($value)?->label);
    }

    private static function money(string $name, string $label): TextInput
    {
        return DecimalInput::make($name)
            ->label($label)
            ->minValue(0);
    }

    /** Há cadastros sem nome, que não podem virar opção. */
    private static function relationFilter(string $column, string $label, string $relationship): SelectFilter
    {
        return SelectFilter::make($column)
            ->label($label)
            ->relationship($relationship, 'nome', fn (Builder $query) => $query->whereNotNull('nome'))
            ->searchable();
    }
}
