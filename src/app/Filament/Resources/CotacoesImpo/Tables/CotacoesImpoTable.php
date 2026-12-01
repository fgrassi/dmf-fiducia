<?php

namespace App\Filament\Resources\CotacoesImpo\Tables;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** cotacaoImpo/list (legado): as colunas e os filtros da lista, da cotação mais nova para a mais antiga. */
class CotacoesImpoTable
{
    private const PERIODS = ['hoje' => 'Hoje', 'semana' => 'Esta Semana', 'mes' => 'Este Mês'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['cliente', 'armador', 'coloader', 'portoOrigem', 'portoDestino', 'items.equipment'])
                ->withExists('embarques'))
            ->defaultSort('cotacao_impo_id', 'desc')
            ->columns([
                IconColumn::make('embarques_exists')
                    ->label('Reserva')
                    ->boolean()
                    ->falseIcon(null),
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('referencia')
                    ->label('Referência')
                    ->searchable(),
                TextColumn::make('armador.nome')
                    ->label('Armador')
                    ->wrap(),
                TextColumn::make('coloader.nome')
                    ->label('Coloader')
                    ->wrap(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem')
                    ->wrap(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino')
                    ->wrap(),
                TextColumn::make('transbordo')
                    ->label('Transbordo')
                    ->wrap(),
                // O legado lista os tipos usados nos itens, sem repetir.
                TextColumn::make('equipamentos')
                    ->label('Equipamentos')
                    ->state(fn (CotacaoImpo $record) => $record->items
                        ->map(fn (CotacaoImpoItem $item) => $item->equipment?->nome)
                        ->filter()
                        ->unique()
                        ->sort()
                        ->values()
                        ->all())
                    ->listWithLineBreaks(),
                TextColumn::make('created_at')
                    ->label('Data criação')
                    ->date('d/m/Y')
                    ->sortable(),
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
                self::registerFilter('pessoa_id', 'Cliente', 'cliente'),
                self::registerFilter('armador_id', 'Armador', 'armador'),
                self::registerFilter('coloader_id', 'Coloader', 'coloader'),
                self::registerFilter('porto_origem_id', 'Porto Origem', 'portoOrigem'),
                self::registerFilter('porto_destino_id', 'Porto Destino', 'portoDestino'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    /** Há cadastros sem nome, que não podem virar opção. */
    private static function registerFilter(string $column, string $label, string $relationship): SelectFilter
    {
        return SelectFilter::make($column)
            ->label($label)
            ->relationship($relationship, 'nome', fn (Builder $query) => $query->whereNotNull('nome'))
            ->searchable();
    }
}
