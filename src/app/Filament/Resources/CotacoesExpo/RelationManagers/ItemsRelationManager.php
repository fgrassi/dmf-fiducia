<?php

namespace App\Filament\Resources\CotacoesExpo\RelationManagers;

use App\Actions\CotacaoExpo\SaveItem;
use App\Actions\CotacaoExpo\SellAtCost;
use App\Filament\Support\DecimalInput;
use App\Models\CmnCurrency;
use App\Models\CotacaoExpoItem;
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
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * cotacaoExpo/loadDespesas, despesas, saveItem, custo e remove (legado): as despesas da cotação por equipamento e nome da despesa,
 * com o cadastro, a edição, o "Vender Custo" e a remoção. Os valores mínimos só aparecem na carga fracionada e a venda em vermelho
 * é a de margem abaixo de 10%.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Despesas';

    /** fin_expenses.ref_unity que a busca esconde: W/M na cotação cheia (FCL) e container na fracionada (LCL). */
    private const WEIGHT_MEASURE_UNIT = 3;

    private const CONTAINER_UNIT = 2;

    private const BILLING = ['p' => 'PP', 'c' => 'CC', 'a' => 'PA', 's' => 'SEG'];

    private const LOCATIONS = [1 => 'Origem', 2 => 'Destino'];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        $lcl = $this->getOwnerRecord()->isLcl();

        return $schema
            ->components([
                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('despesa_id')
                            ->label('Despesa')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => $this->searchExpenses($search))
                            ->getOptionLabelUsing(fn ($value) => FinExpenses::with('unity')->find($value)?->label),
                        Select::make('tipo_container_id')
                            ->label('Equipamento')
                            ->options(fn () => $this->getOwnerRecord()->equipamentos()->pluck('equipment.nome', 'tipo_container_id')),
                        Select::make('tipo_cobranca')
                            ->label('Tipo de Cobrança')
                            ->options(self::BILLING)
                            ->default('p')
                            ->required(),
                        self::currency('moeda_compra_id', 'Moeda Custo')
                            ->required(),
                        self::amount('valor_compra', 'Custo')
                            ->default(0),
                        self::amount('compra_minimo', 'Custo Mínimo')
                            ->visible($lcl),
                        self::currency('moeda_venda_id', 'Moeda Venda')
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('profit', null)),
                        // O profit tem prioridade sobre a venda; ao digitar a venda, o profit antigo sai.
                        self::amount('valor_venda', 'Venda')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set) => $set('profit', null)),
                        self::amount('venda_minimo', 'Venda Mínima')
                            ->visible($lcl),
                        self::amount('profit', 'Profit')
                            ->minValue(null)
                            ->helperText('Maior que zero: a venda passa a ser o custo mais o profit, na moeda do custo.'),
                        Select::make('local')
                            ->label('Local de Cobrança')
                            ->options(self::LOCATIONS),
                    ]),
                Grid::make(4)
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('all_in')
                            ->label('Incluso no Frete'),
                        Toggle::make('oculta')
                            ->label('Oculta'),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        $lcl = $this->getOwnerRecord()->isLcl();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['expense', 'equipment', 'purchaseCurrency', 'saleCurrency']))
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy('tipo_container_id')
                ->orderBy(FinExpenses::query()->select('name')->whereColumn('fin_expenses.id', 'cotacao_expo_item.despesa_id'))
                ->orderBy('cotacao_expo_item_id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('despesa')
                    ->label('Despesa')
                    ->state(fn (CotacaoExpoItem $record) => $record->expense?->label)
                    ->color(fn (CotacaoExpoItem $record) => $record->hasLowMargin() ? 'danger' : null)
                    ->wrap(),
                TextColumn::make('equipment.nome')
                    ->label('Equipamento'),
                self::money('valor_compra', 'Compra', 'purchaseCurrency'),
                self::money('compra_minimo', 'Compra (Min)', 'purchaseCurrency')
                    ->visible($lcl),
                self::money('valor_venda', 'Venda', 'saleCurrency')
                    ->color(fn (CotacaoExpoItem $record) => $record->hasLowMargin() ? 'danger' : null),
                self::money('venda_minimo', 'Venda (Min)', 'saleCurrency')
                    ->visible($lcl),
                self::flag('all_in', 'Frete'),
                self::flag('oculta', 'Oculta'),
                IconColumn::make('origem')
                    ->label('Origem')
                    ->state(fn (CotacaoExpoItem $record) => (int) $record->local === 1)
                    ->boolean()
                    ->falseIcon(null),
                IconColumn::make('destino')
                    ->label('Destino')
                    ->state(fn (CotacaoExpoItem $record) => (int) $record->local === 2)
                    ->boolean()
                    ->falseIcon(null),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar despesa')
                    ->modelLabel('despesa')
                    ->modalWidth('5xl')
                    ->using(fn (array $data, CreateAction $action) => $this->save(null, $data, $action)),
            ])
            ->recordActions([
                Action::make('venderCusto')
                    ->label('Vender custo')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(fn (CotacaoExpoItem $record) => app(SellAtCost::class)($record)),
                EditAction::make()
                    ->modelLabel('despesa')
                    ->modalWidth('5xl')
                    ->mutateRecordDataUsing(fn (array $data) => $data + ['profit' => self::currentProfit($data)])
                    ->using(fn (CotacaoExpoItem $record, array $data, EditAction $action) => $this->save($record, $data, $action)),
                DeleteAction::make()
                    ->label('Remover')
                    ->modalHeading('Remover a despesa selecionada?'),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    private function save(?CotacaoExpoItem $item, array $data, Action $action): CotacaoExpoItem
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
     * booking/ajaxCotacaoExpo e ajaxLcl (legado): despesas de exportação ou das duas operações. Com peso ou volume numa cotação
     * fracionada a lista é a do LCL.
     *
     * @return Collection<int, string>
     */
    private function searchExpenses(string $search): Collection
    {
        $quotation = $this->getOwnerRecord();
        $fractional = ($quotation->peso > 0 || $quotation->volume > 0) && $quotation->isLcl();

        return FinExpenses::query()
            ->with('unity')
            ->whereIn('operation_type', ['e', 'b'])
            ->where('ref_unity', '<>', $fractional ? self::CONTAINER_UNIT : self::WEIGHT_MEASURE_UNIT)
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

    /** O valor de uma despesa incluída no frete sai como "INCLUSO", como no legado. */
    private static function money(string $name, string $label, string $currency): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->formatStateUsing(fn ($state, CotacaoExpoItem $record) => $name === 'valor_venda' && $record->all_in
                ? 'INCLUSO'
                : trim($record->{$currency}?->symbol.' '.number_format((float) $state, 2, ',', '.')))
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
