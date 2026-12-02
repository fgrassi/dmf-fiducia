<?php

namespace App\Filament\Resources\CotacoesExpo\RelationManagers;

use App\Models\CotacaoExpoItem;
use App\Models\FinExpenses;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * cotacaoExpo/loadDespesas (legado): as despesas da cotação por equipamento e nome da despesa. Os valores mínimos só aparecem
 * na carga fracionada e a venda em vermelho é a de margem abaixo de 10%.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Despesas';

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
            ]);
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
