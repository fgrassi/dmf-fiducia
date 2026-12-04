<?php

namespace App\Filament\Resources\CotacoesXls\RelationManagers;

use App\Actions\CotacaoXls\TariffFees;
use App\Models\Armador;
use App\Models\CmnCurrency;
use App\Models\CotacaoXlsArmadorDespesa;
use App\Models\FinExpenses;
use App\Models\Porto;
use App\Models\TipoContainer;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * cotacaoXls/loadItens, a parte de baixo (legado): as taxas de destino de um armador (a página monta uma tabela por armador), uma
 * linha por despesa e uma coluna por destino e equipamento do tarifário, com a moeda, o valor e o profit editados num modal ao clicar
 * na célula. A célula que ainda não existe é criada ao ser editada (editMoedaE, editValorE e editProfitE).
 *
 * Diferença do legado, por correção: o profit de uma célula nova é gravado no profit (editProfitE gravava no valor).
 */
class FeesRelationManager extends RelationManager
{
    protected static string $relationship = 'despesas';

    protected static ?string $title = 'Taxas de destino';

    public int $armadorId;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $quotation = $this->getOwnerRecord();
        $equipments = TipoContainer::query()->whereKey($quotation->equipmentIds())->pluck('nome', 'tipo_container_id');
        $ports = Porto::query()->whereKey($quotation->destinationIds())->pluck('nome', 'porto_id');
        $currencies = CmnCurrency::query()->orderBy('name')->pluck('symbol', 'id');
        $amount = fn ($value) => $value === null ? null : number_format((float) $value, 2, ',', '.');
        $columns = [];

        foreach ($quotation->destinationIds() as $port) {
            foreach ($quotation->equipmentIds() as $equipment) {
                $label = ($ports[$port] ?? $port).' · '.($equipments[$equipment] ?? $equipment);
                $cell = fn (CotacaoXlsArmadorDespesa $record) => app(TariffFees::class)->cell($quotation, (int) $record->armador_id, (int) $record->despesa_id, $port, $equipment);

                $columns[] = TextColumn::make("taxa_{$port}_{$equipment}")
                    ->label($label)
                    ->state(fn (CotacaoXlsArmadorDespesa $record) => ($fee = $cell($record))->valor === null && $fee->profit === null ? null : trim(($currencies[$fee->moeda_id] ?? '').' '.($amount($fee->valor) ?? '—')))
                    ->description(fn (CotacaoXlsArmadorDespesa $record) => ($profit = $amount($cell($record)->profit)) === null ? null : "Profit {$profit}")
                    ->placeholder('definir')
                    ->action(Action::make("taxa_{$port}_{$equipment}")
                        ->modalHeading(fn (CotacaoXlsArmadorDespesa $record) => $record->expense?->label.' · '.$label)
                        ->modalWidth('md')
                        ->modalSubmitActionLabel('Salvar')
                        ->fillForm(fn (CotacaoXlsArmadorDespesa $record) => $cell($record)->only(['moeda_id', 'valor', 'profit']))
                        ->schema([
                            Select::make('moeda_id')
                                ->label('Moeda')
                                ->options($currencies),
                            TextInput::make('valor')
                                ->label('Valor')
                                ->numeric()
                                ->step(0.01),
                            TextInput::make('profit')
                                ->label('Profit')
                                ->numeric()
                                ->step(0.01),
                        ])
                        ->action(fn (CotacaoXlsArmadorDespesa $record, array $data) => $cell($record)->fill($data)->save()));
            }
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('expense.unity')
                ->whereIn('cotacao_xls_armador_despesa_id', fn (QueryBuilder $q) => $q
                    ->from('cotacao_xls_armador_despesa')
                    ->selectRaw('min(cotacao_xls_armador_despesa_id)')
                    ->where('cotacao_xls_id', $quotation->getKey())
                    ->where('armador_id', $this->armadorId)
                    ->groupBy('despesa_id'))
                ->reorder()
                ->orderBy('cotacao_xls_armador_despesa_id'))
            ->heading(Armador::query()->whereKey($this->armadorId)->value('nome'))
            ->paginated(false)
            ->columns([
                TextColumn::make('expense.label')
                    ->label('Despesa')
                    ->wrap(),
                ...$columns,
            ])
            ->headerActions([
                Action::make('incluirDespesa')
                    ->label('Incluir despesa')
                    ->icon('heroicon-o-plus')
                    ->modalWidth('md')
                    ->schema([
                        Select::make('despesa_id')
                            ->label('Despesa')
                            ->required()
                            ->searchable()
                            ->options(fn () => FinExpenses::query()
                                ->with('unity')
                                ->whereIn('operation_type', ['i', 'b'])
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (FinExpenses $expense) => [$expense->getKey() => $expense->label])),
                    ])
                    ->action(fn (array $data) => app(TariffFees::class)->add($quotation, $this->armadorId, (int) $data['despesa_id'])),
            ])
            ->recordActions([
                Action::make('remover')
                    ->label('Remover')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Remover a despesa?')
                    ->modalDescription('Sai a despesa de todos os destinos e equipamentos do armador. Esta ação não pode ser desfeita!')
                    ->action(fn (CotacaoXlsArmadorDespesa $record) => app(TariffFees::class)->remove($quotation, (int) $record->armador_id, (int) $record->despesa_id)),
            ]);
    }
}
