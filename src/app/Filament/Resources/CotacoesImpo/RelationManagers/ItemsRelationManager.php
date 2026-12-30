<?php

namespace App\Filament\Resources\CotacoesImpo\RelationManagers;

use App\Actions\CotacaoImpo\ImportMatrixValues;
use App\Actions\CotacaoImpo\ItemChecks;
use App\Actions\CotacaoImpo\SaveItem;
use App\Actions\CotacaoImpo\SellAtCost;
use App\Filament\Support\DecimalInput;
use App\Models\CmnCurrency;
use App\Models\CotacaoImpoItem;
use App\Models\FinExpenses;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * cotacaoImpo/loadDespesas, despesas, saveItem, custo e remove (legado): as despesas da cotação, na ordem do legado (origem,
 * equipamento e nome da despesa), com o cadastro, a edição, o "Vender Custo" e a remoção, os avisos de conferência de cada linha
 * (ver ItemChecks) e o de spread do frete abaixo da lista.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Despesas';

    /** fin_expenses.ref_unity que a busca esconde: W/M na cotação cheia (FCL) e container na fracionada (LCL). */
    private const WEIGHT_MEASURE_UNIT = 3;

    private const CONTAINER_UNIT = 2;

    /** @var ?array<int, array{low_margin: bool, carrier: bool, broker: bool, client: bool, difference: ?string}> */
    protected ?array $checks = null;

    public function isReadOnly(): bool
    {
        return false;
    }

    /** Os avisos são recalculados a cada desenho da tela, já com o que a ação da requisição gravou. */
    public function rendering(): void
    {
        $this->checks = null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
                View::make('filament.cotacoes-impo.freight-spread'),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        // Só a despesa nova recebe o padrão de IOF; na edição fica o que está gravado.
        $suggestIof = function (Get $get, Set $set, string $operation): void {
            if ($operation === 'create') {
                $set('iof', app(ImportMatrixValues::class)->hasIof((int) $get('despesa_id'), (int) ($get('moeda_venda_id') ?: $get('moeda_compra_id'))));
            }
        };

        return $schema
            ->components([
                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('despesa_id')
                            ->label('Despesa')
                            ->required()
                            ->searchable()
                            ->live()
                            ->getSearchResultsUsing(fn (string $search) => $this->searchExpenses($search))
                            ->getOptionLabelUsing(fn ($value) => FinExpenses::with('unity')->find($value)?->label)
                            ->afterStateUpdated($suggestIof),
                        Select::make('tipo_container_id')
                            ->label('Equipamento')
                            ->options(fn () => $this->getOwnerRecord()->equipamentos()->pluck('equipment.nome', 'tipo_container_id')),
                        Select::make('tipo_cobranca')
                            ->label('Tipo de Cobrança')
                            ->options(CotacaoImpoItem::BILLING)
                            ->default('p')
                            ->required(),
                        self::currency('moeda_compra_id', 'Moeda Custo')
                            ->required()
                            ->live()
                            ->afterStateUpdated($suggestIof),
                        self::amount('valor_compra', 'Custo')
                            ->required()
                            ->default(0),
                        self::amount('compra_minimo', 'Custo Mínimo'),
                        self::currency('moeda_venda_id', 'Moeda Venda')
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, string $operation) use ($suggestIof) {
                                $set('profit', null);
                                $suggestIof($get, $set, $operation);
                            }),
                        // O profit tem prioridade sobre a venda; ao digitar a venda, o profit antigo sai.
                        self::amount('valor_venda', 'Venda')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set) => $set('profit', null)),
                        self::amount('venda_minimo', 'Venda Mínima'),
                        self::amount('profit', 'Profit')
                            ->minValue(null)
                            ->helperText('Maior que zero: a venda passa a ser o custo mais o profit, na moeda do custo.'),
                        TextInput::make('observacao')
                            ->label('Observação')
                            ->maxLength(255)
                            ->columnSpan(2),
                    ]),
                Grid::make(4)
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('all_in')
                            ->label('Incluso no Frete'),
                        Toggle::make('oculta')
                            ->label('Oculta'),
                        Toggle::make('origem')
                            ->label('Origem'),
                        Toggle::make('iof')
                            ->label('IOF'),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['expense.unity', 'equipment', 'purchaseCurrency', 'saleCurrency']))
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy('origem')
                ->orderBy('tipo_container_id')
                ->orderBy(FinExpenses::query()->select('name')->whereColumn('fin_expenses.id', 'cotacao_impo_item.despesa_id'))
                ->orderBy('cotacao_impo_item_id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('despesa')
                    ->label('Despesa')
                    ->state(fn (CotacaoImpoItem $record) => $record->expense?->label)
                    ->color(fn (CotacaoImpoItem $record) => $this->check($record, 'low_margin') ? 'danger' : null)
                    ->tooltip(fn (CotacaoImpoItem $record) => $this->check($record, 'low_margin') ? 'Margem abaixo de 10%' : null)
                    ->wrap(),
                TextColumn::make('equipment.nome')
                    ->label('Equipamento'),
                self::money('valor_compra', 'Custo', 'purchaseCurrency'),
                self::money('compra_minimo', 'Custo Mín.', 'purchaseCurrency'),
                self::money('valor_venda', 'Venda', 'saleCurrency')
                    ->color(fn (CotacaoImpoItem $record) => $this->check($record, 'low_margin') ? 'danger' : null),
                self::money('venda_minimo', 'Venda Mín.', 'saleCurrency'),
                TextColumn::make('tipo_cobranca')
                    ->label('Cobrança')
                    ->formatStateUsing(fn (string $state) => CotacaoImpoItem::BILLING[$state] ?? $state),
                TextColumn::make('observacao')
                    ->label('Observação')
                    ->wrap(),
                self::flag('all_in', 'Frete'),
                self::flag('origem', 'Origem'),
                self::flag('oculta', 'Oculta'),
                TextColumn::make('iof')
                    ->label('IOF')
                    ->state(fn (CotacaoImpoItem $record) => $record->iof ? 'SIM' : 'NÃO'),
                $this->matrixMark('carrier', 'A', 'Matriz Armador'),
                $this->matrixMark('broker', 'D', 'Matriz Despachante'),
                $this->matrixMark('client', 'C', 'Matriz Cliente'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar despesa')
                    ->modelLabel('despesa')
                    ->modalWidth('5xl')
                    ->using(fn (array $data, CreateAction $action) => $this->save(null, $data, $action)),
            ])
            ->recordActions([
                Action::make('diferencaMatrizes')
                    ->label('Diferença de valores nas matrizes')
                    ->iconButton()
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('warning')
                    ->visible(fn (CotacaoImpoItem $record) => $this->check($record, 'difference') !== null)
                    ->modalHeading('Diferença de Valores nas Matrizes')
                    ->modalDescription(fn (CotacaoImpoItem $record) => new HtmlString(nl2br(e($this->check($record, 'difference')))))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Fechar'),
                Action::make('venderCusto')
                    ->label('Vender custo')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(fn (CotacaoImpoItem $record) => app(SellAtCost::class)($record)),
                EditAction::make()
                    ->modelLabel('despesa')
                    ->modalWidth('5xl')
                    ->mutateRecordDataUsing(fn (array $data) => $data + ['profit' => self::currentProfit($data)])
                    ->using(fn (CotacaoImpoItem $record, array $data, EditAction $action) => $this->save($record, $data, $action)),
                DeleteAction::make()
                    ->label('Remover')
                    ->modalHeading('Remover a despesa selecionada?'),
            ]);
    }

    private function check(CotacaoImpoItem $item, string $warning): bool|string|null
    {
        $this->checks ??= app(ItemChecks::class)($this->getOwnerRecord()->fresh());

        return $this->checks[$item->getKey()][$warning] ?? null;
    }

    private function matrixMark(string $matrix, string $label, string $title): IconColumn
    {
        return IconColumn::make("matriz_{$matrix}")
            ->label($label)
            ->headerTooltip($title)
            ->state(fn (CotacaoImpoItem $record) => (bool) $this->check($record, $matrix))
            ->boolean()
            ->falseIcon(null);
    }

    /** @param  array<string, mixed>  $data */
    private function save(?CotacaoImpoItem $item, array $data, Action $action): CotacaoImpoItem
    {
        try {
            return app(SaveItem::class)($this->getOwnerRecord(), $data, $item);
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
            $action->halt();
        }
    }

    /**
     * booking/ajaxCotacaoImpo e ajaxLcl (legado): despesas de importação ou das duas operações. Com peso ou volume a cotação é
     * fracionada.
     *
     * @return Collection<int, string>
     */
    private function searchExpenses(string $search): Collection
    {
        $quotation = $this->getOwnerRecord();
        $hiddenUnit = $quotation->peso > 0 || $quotation->volume > 0 ? self::CONTAINER_UNIT : self::WEIGHT_MEASURE_UNIT;

        return FinExpenses::query()
            ->with('unity')
            ->whereIn('operation_type', ['i', 'b'])
            ->where('ref_unity', '<>', $hiddenUnit)
            ->where('name', 'like', "%{$search}%")
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (FinExpenses $expense) => [$expense->id => $expense->label]);
    }

    /** @param  array<string, mixed>  $item  como no legado, o profit só aparece quando custo e venda são na mesma moeda */
    private static function currentProfit(array $item): ?float
    {
        return (float) $item['valor_venda'] && (float) $item['valor_compra'] && (int) $item['moeda_compra_id'] === (int) $item['moeda_venda_id']
            ? round($item['valor_venda'] - $item['valor_compra'], 4)
            : null;
    }

    private static function currency(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->options(fn () => CmnCurrency::query()
                ->orderBy('name')
                ->get()
                ->mapWithKeys(fn (CmnCurrency $currency) => [$currency->id => "{$currency->symbol} - {$currency->name}"]));
    }

    private static function amount(string $name, string $label): TextInput
    {
        return DecimalInput::make($name)
            ->label($label)
            ->minValue(0)
            ->maxValue(99999999);
    }

    private static function money(string $name, string $label, string $currency): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state, CotacaoImpoItem $record) => trim($record->{$currency}?->symbol.' '.number_format((float) $state, 2, ',', '.')))
            ->placeholder('-')
            ->alignEnd();
    }

    private static function flag(string $name, string $label): IconColumn
    {
        return IconColumn::make($name)
            ->label($label)
            ->boolean()
            ->falseIcon(null);
    }
}
