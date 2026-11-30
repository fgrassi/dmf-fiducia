<?php

namespace App\Filament\Resources\CotacoesImpo\RelationManagers;

use App\Models\CotacaoImpoItem;
use App\Models\FinExpenses;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** cotacaoImpo/loadDespesas (legado): as despesas da cotação, na ordem do legado (origem, equipamento e nome da despesa). */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Despesas';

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
                    ->wrap(),
                TextColumn::make('equipment.nome')
                    ->label('Equipamento'),
                self::money('valor_compra', 'Custo', 'purchaseCurrency'),
                self::money('compra_minimo', 'Custo Mín.', 'purchaseCurrency'),
                self::money('valor_venda', 'Venda', 'saleCurrency'),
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
            ]);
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
