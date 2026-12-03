<?php

namespace App\Filament\Resources\CotacoesXls\RelationManagers;

use App\Actions\CotacaoXls\TariffFees;
use App\Models\CmnCurrency;
use App\Models\CotacaoXlsArmadorDespesa;
use App\Models\FinExpenses;
use App\Models\Porto;
use App\Models\TipoContainer;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * cotacaoXls/loadItens, a parte de baixo (legado): as taxas de destino, uma linha por armador e despesa, com a moeda, o valor e o
 * profit de cada destino e equipamento do tarifário. A célula que ainda não existe é criada ao ser editada (editMoedaE, editValorE
 * e editProfitE).
 *
 * Diferença do legado, por correção: o profit de uma célula nova é gravado no profit (editProfitE gravava no valor).
 */
class FeesRelationManager extends RelationManager
{
    protected static string $relationship = 'despesas';

    protected static ?string $title = 'Taxas de destino';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $quotation = $this->getOwnerRecord();
        $equipments = TipoContainer::query()->whereKey($quotation->equipmentIds())->pluck('nome', 'tipo_container_id');
        $ports = Porto::query()->whereKey($quotation->destinationIds())->pluck('nome', 'porto_id');
        $columns = [];

        foreach ($quotation->destinationIds() as $port) {
            foreach ($quotation->equipmentIds() as $equipment) {
                $cell = fn (CotacaoXlsArmadorDespesa $record) => app(TariffFees::class)->cell($quotation, (int) $record->armador_id, (int) $record->despesa_id, $port, $equipment);

                $columns[] = ColumnGroup::make(($ports[$port] ?? $port).' · '.($equipments[$equipment] ?? $equipment), [
                    SelectColumn::make("taxa_{$port}_{$equipment}_moeda")
                        ->label('Moeda')
                        ->options(fn () => CmnCurrency::query()->orderBy('name')->pluck('symbol', 'id'))
                        ->state(fn (CotacaoXlsArmadorDespesa $record) => $cell($record)->moeda_id)
                        ->updateStateUsing(fn (CotacaoXlsArmadorDespesa $record, $state) => $cell($record)->fill(['moeda_id' => $state])->save()),
                    ...collect(['valor' => 'Valor', 'profit' => 'Profit'])->map(fn (string $label, string $column) => TextInputColumn::make("taxa_{$port}_{$equipment}_{$column}")
                        ->label($label)
                        ->type('number')
                        ->step(0.01)
                        ->rules(['nullable', 'numeric'])
                        ->state(fn (CotacaoXlsArmadorDespesa $record) => $cell($record)->{$column})
                        ->updateStateUsing(fn (CotacaoXlsArmadorDespesa $record, $state) => $cell($record)->fill([$column => $state === null || $state === '' ? null : (float) $state])->save()))
                        ->values()
                        ->all(),
                ]);
            }
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['armador', 'expense.unity'])
                ->whereIn('cotacao_xls_armador_despesa_id', fn (QueryBuilder $q) => $q
                    ->from('cotacao_xls_armador_despesa')
                    ->selectRaw('min(cotacao_xls_armador_despesa_id)')
                    ->where('cotacao_xls_id', $quotation->getKey())
                    ->groupBy('armador_id', 'despesa_id'))
                ->reorder()
                ->orderBy('armador_id')
                ->orderBy('cotacao_xls_armador_despesa_id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('armador.nome')
                    ->label('Armador')
                    ->wrap(),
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
                        Select::make('armador_id')
                            ->label('Armador')
                            ->required()
                            ->options(fn () => $quotation->items()->with('armador')->get()->pluck('armador.nome', 'armador_id')),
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
                    ->action(fn (array $data) => app(TariffFees::class)->add($quotation, (int) $data['armador_id'], (int) $data['despesa_id'])),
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
