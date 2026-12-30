<?php

namespace App\Filament\Resources\CotacoesImpoAereo\RelationManagers;

use App\Actions\CotacaoImpo\SellAtCost;
use App\Actions\CotacaoImpoAereo\SaveItem;
use App\Filament\Resources\BrokerExpenses\BrokerExpenseResource;
use App\Filament\Support\DecimalInput;
use App\Models\CmnCurrency;
use App\Models\CotacaoImpoAereoItem;
use App\Models\CotacaoImpoItem;
use App\Models\FinExpenses;
use App\Models\TipoContainer;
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

/** cotacaoImpoAereo/loadDespesas, despesas, saveItem, custo e remove (legado): as despesas da cotação, na ordem em que entraram. */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Despesas';

    /** booking/ajax sem reserva (legado): as unidades de cobrança das cotações, sem as despesas 1576 e 1577. */
    private const UNITS = [1, 2, 3, 5];

    private const HIDDEN_EXPENSES = [1576, 1577];

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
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
                            ->required()
                            ->options(fn () => TipoContainer::query()->where('tipo_embarque', 'a')->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                        Select::make('tipo_cobranca')
                            ->label('Tipo de Cobrança')
                            ->options(CotacaoImpoItem::BILLING)
                            ->default('p')
                            ->required(),
                        Select::make('tipo_despesa')
                            ->label('Tipo de Despesa')
                            ->options(CotacaoImpoAereoItem::TYPES)
                            ->default('f')
                            ->required()
                            ->selectablePlaceholder(false),
                        TextInput::make('observacao')
                            ->label('Observação')
                            ->maxLength(255)
                            ->columnSpan(2),
                        self::currency('moeda_compra_id', 'Moeda Custo')
                            ->required(),
                        self::amount('valor_compra', 'Custo')
                            ->default(0),
                        self::amount('compra_minimo', 'Custo Mínimo'),
                        self::currency('moeda_venda_id', 'Moeda Venda'),
                        // Como no legado, o profit só vale sem venda; ao digitar a venda, o profit antigo sai.
                        self::amount('valor_venda', 'Venda')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set) => $set('profit', null)),
                        self::amount('venda_minimo', 'Venda Mínima'),
                        self::amount('profit', 'Profit')
                            ->minValue(null)
                            ->helperText('Com a venda em branco ou zero, a venda passa a ser o custo mais o profit, na moeda do custo.'),
                        self::amount('perc', '% (Frete)')
                            ->helperText('A venda é esse percentual do frete aéreo.'),
                    ]),
                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('all_in')
                            ->label('Incluso no Frete'),
                        Toggle::make('oculta')
                            ->label('Oculta'),
                        Toggle::make('iof')
                            ->label('IOF'),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['expense.unity', 'equipment', 'purchaseCurrency', 'saleCurrency']))
            ->defaultSort('cotacao_impo_aereo_item_id')
            ->paginated(false)
            ->columns([
                TextColumn::make('despesa')
                    ->label('Despesa')
                    ->state(fn (CotacaoImpoAereoItem $record) => $record->expense?->label)
                    ->color(fn (CotacaoImpoAereoItem $record) => $record->hasLowMargin() ? 'danger' : null)
                    ->tooltip(fn (CotacaoImpoAereoItem $record) => $record->hasLowMargin() ? 'Margem abaixo de 10%' : null)
                    ->wrap(),
                TextColumn::make('equipment.nome')
                    ->label('Equipamento'),
                self::money('valor_compra', 'Custo', 'purchaseCurrency'),
                self::money('compra_minimo', 'Custo Mín.', 'purchaseCurrency'),
                self::money('valor_venda', 'Venda', 'saleCurrency')
                    ->color(fn (CotacaoImpoAereoItem $record) => $record->hasLowMargin() ? 'danger' : null),
                self::money('venda_minimo', 'Venda Mín.', 'saleCurrency'),
                TextColumn::make('perc')
                    ->label('% (Frete)')
                    ->numeric(2, ',', '.')
                    ->alignEnd(),
                TextColumn::make('tipo_cobranca')
                    ->label('Cobrança')
                    ->formatStateUsing(fn (string $state) => CotacaoImpoItem::BILLING[$state] ?? $state),
                TextColumn::make('tipo_despesa')
                    ->label('Tipo de Despesa')
                    ->formatStateUsing(fn (string $state) => CotacaoImpoAereoItem::TYPES[$state] ?? $state),
                TextColumn::make('observacao')
                    ->label('Observação')
                    ->wrap(),
                self::flag('all_in', 'Frete'),
                self::flag('oculta', 'Oculta'),
                TextColumn::make('iof')
                    ->label('IOF')
                    ->state(fn (CotacaoImpoAereoItem $record) => $record->iof ? 'SIM' : 'NÃO'),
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
                    ->action(fn (CotacaoImpoAereoItem $record) => app(SellAtCost::class)($record)),
                EditAction::make()
                    ->modelLabel('despesa')
                    ->modalWidth('5xl')
                    ->mutateRecordDataUsing(fn (array $data) => $data + ['profit' => (float) $data['valor_venda'] && (float) $data['valor_compra'] ? round($data['valor_venda'] - $data['valor_compra'], 4) : null])
                    ->using(fn (CotacaoImpoAereoItem $record, array $data, EditAction $action) => $this->save($record, $data, $action)),
                DeleteAction::make()
                    ->label('Remover')
                    ->modalHeading('Remover a despesa selecionada?'),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    private function save(?CotacaoImpoAereoItem $item, array $data, Action $action): CotacaoImpoAereoItem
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
     * booking/ajax sem reserva (legado): quem só tem import ou só export vê as despesas da sua operação e as das duas.
     *
     * @return Collection<int, string>
     */
    private function searchExpenses(string $search): Collection
    {
        $operation = auth()->user()?->onlyOperation();

        return FinExpenses::query()
            ->with('unity')
            ->whereIn('ref_unity', self::UNITS)
            ->whereNotIn('id', self::HIDDEN_EXPENSES)
            ->when($operation, fn (Builder $query) => $query->whereIn('operation_type', [$operation, 'b']))
            ->where('name', 'like', "%{$search}%")
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (FinExpenses $expense) => [$expense->id => $expense->label.' ('.(BrokerExpenseResource::TYPES[$expense->operation_type] ?? '').')']);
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
            ->formatStateUsing(fn ($state, CotacaoImpoAereoItem $record) => trim($record->{$currency}?->symbol.' '.number_format((float) $state, 2, ',', '.')))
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
