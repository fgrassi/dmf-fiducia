<?php

namespace App\Filament\Resources\CotacoesXls\RelationManagers;

use App\Actions\CotacaoXls\AddCarrier;
use App\Actions\CotacaoXls\CarrierNotes;
use App\Actions\CotacaoXls\ImportMatrices;
use App\Actions\CotacaoXls\SaveRoute;
use App\Models\Armador;
use App\Models\CmnCurrency;
use App\Models\CotacaoXlsItem;
use App\Models\CotacaoXlsItemValor;
use App\Models\Pessoa;
use App\Models\Porto;
use App\Models\TipoContainer;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * cotacaoXls/loadItens, a parte de cima (legado): uma linha por rota de armador, com o frete de cada equipamento (moeda, valor e
 * profit) e o transit time, a rota e o free time editáveis na própria tabela. Armador, agente, portos e validades mudam pela edição
 * da linha, que reimporta as matrizes.
 */
class RoutesRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Rotas';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('armador_id')
                    ->label('Armador')
                    ->required()
                    ->searchable()
                    ->options(fn () => self::carriers()),
                Select::make('agente_id')
                    ->label('Agente')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                        ->where('nome', 'like', "%{$search}%")
                        ->whereExists(fn (QueryBuilder $q) => $q->from('pessoa_tipo_pessoa as t')->whereColumn('t.pessoa_id', 'pessoa.pessoa_id')->where('t.tipo_pessoa_id', 1))
                        ->whereExists(fn (QueryBuilder $q) => $q->from('agente_pais as a')->whereColumn('a.agente_id', 'pessoa.pessoa_id')->where('a.restricao', 0))
                        ->orderBy('nome')
                        ->limit(30)
                        ->pluck('nome', 'pessoa_id'))
                    ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome')),
                self::port('porto_origem_id', 'Origem'),
                self::port('porto_destino_id', 'Destino'),
                DatePicker::make('validade')
                    ->label('Validade Inicial'),
                DatePicker::make('validade_final')
                    ->label('Validade Final'),
            ]);
    }

    public function table(Table $table): Table
    {
        $equipments = TipoContainer::query()->whereKey($this->getOwnerRecord()->equipmentIds())->pluck('nome', 'tipo_container_id');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['armador', 'agente', 'portoOrigem', 'portoDestino', 'valores']))
            ->paginated(false)
            ->columns([
                TextColumn::make('armador.nome')
                    ->label('Armador')
                    ->wrap(),
                TextColumn::make('agente.nome')
                    ->label('Agente')
                    ->wrap(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem')
                    ->wrap(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino')
                    ->wrap(),
                ...$this->getOwnerRecord()->equipmentIds()->map(fn (int $equipment) => ColumnGroup::make((string) ($equipments[$equipment] ?? $equipment), [
                    SelectColumn::make("frete_{$equipment}_moeda")
                        ->label('Moeda')
                        ->options(fn () => CmnCurrency::query()->orderBy('name')->pluck('symbol', 'id'))
                        ->selectablePlaceholder(false)
                        ->state(fn (CotacaoXlsItem $record) => self::freight($record, $equipment)?->moeda_id)
                        ->disabled(fn (CotacaoXlsItem $record) => ! self::freight($record, $equipment))
                        ->updateStateUsing(fn (CotacaoXlsItem $record, $state) => self::freight($record, $equipment)?->update(['moeda_id' => $state])),
                    self::amount("frete_{$equipment}_valor", 'Valor', fn (CotacaoXlsItem $record) => self::freight($record, $equipment), 'valor'),
                    self::amount("frete_{$equipment}_profit", 'Profit', fn (CotacaoXlsItem $record) => self::freight($record, $equipment), 'profit'),
                ]))->all(),
                TextInputColumn::make('transit_time')
                    ->label('Transit Time')
                    ->type('number')
                    ->rules(['nullable', 'integer', 'min:0']),
                TextInputColumn::make('rota')
                    ->label('Rota')
                    ->rules(['nullable', 'max:255']),
                TextColumn::make('validade')
                    ->label('Validade Inicial')
                    ->date('d/m/Y'),
                TextColumn::make('validade_final')
                    ->label('Validade Final')
                    ->date('d/m/Y'),
                TextInputColumn::make('free_time')
                    ->label('Free Time')
                    ->type('number')
                    ->rules(['nullable', 'integer', 'min:0']),
            ])
            ->headerActions([
                Action::make('incluirArmador')
                    ->label('Incluir armador')
                    ->icon('heroicon-o-plus')
                    ->modalWidth('md')
                    ->schema([
                        Select::make('armador_id')
                            ->label('Armador')
                            ->required()
                            ->searchable()
                            ->options(fn () => self::carriers()),
                    ])
                    ->action(fn (array $data) => app(AddCarrier::class)($this->getOwnerRecord(), (int) $data['armador_id'])),
            ])
            ->recordActions([
                EditAction::make()
                    ->modelLabel('rota')
                    ->using(function (CotacaoXlsItem $record, array $data, EditAction $action) {
                        try {
                            return app(SaveRoute::class)($record, $data);
                        } catch (DomainException $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();
                            $action->halt();
                        }
                    }),
                Action::make('observacao')
                    ->label('Observação do armador')
                    ->icon('heroicon-o-chat-bubble-bottom-center-text')
                    ->color('gray')
                    ->fillForm(fn (CotacaoXlsItem $record) => ['observacao' => app(CarrierNotes::class)->get((int) $record->cotacao_xls_id, (int) $record->armador_id)])
                    ->schema([
                        Textarea::make('observacao')
                            ->label('Observação')
                            ->helperText('Uma por armador; vai para o Excel ao lado das taxas dele.')
                            ->rows(6),
                    ])
                    ->action(fn (CotacaoXlsItem $record, array $data) => app(CarrierNotes::class)->save((int) $record->cotacao_xls_id, (int) $record->armador_id, $data['observacao'])),
                Action::make('atualizarMatrizes')
                    ->label('Atualizar valores das matrizes')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('As taxas de destino do armador neste destino voltam aos valores das matrizes do armador, do agente e do cliente.')
                    ->visible(fn (CotacaoXlsItem $record) => (bool) $record->porto_destino_id)
                    ->action(fn (CotacaoXlsItem $record) => app(ImportMatrices::class)($record)),
                DeleteAction::make()
                    ->modalHeading('Remover a rota?')
                    ->modalDescription('Esta ação não pode ser desfeita!'),
            ]);
    }

    private static function freight(CotacaoXlsItem $route, int $equipment): ?CotacaoXlsItemValor
    {
        return $route->valores->firstWhere('tipo_container_id', $equipment);
    }

    /** @param  callable(CotacaoXlsItem): ?CotacaoXlsItemValor  $freight */
    private static function amount(string $name, string $label, callable $freight, string $column): TextInputColumn
    {
        return TextInputColumn::make($name)
            ->label($label)
            ->type('number')
            ->step(0.01)
            ->rules(['nullable', 'numeric'])
            ->state(fn (CotacaoXlsItem $record) => $freight($record)?->{$column})
            ->disabled(fn (CotacaoXlsItem $record) => ! $freight($record))
            ->updateStateUsing(fn (CotacaoXlsItem $record, $state) => $freight($record)?->update([$column => (float) $state]));
    }

    /** @return array<int, string> */
    private static function carriers(): array
    {
        return Armador::query()->where('nome', '<>', '')->orderBy('nome')->pluck('nome', 'armador_id')->all();
    }

    /** cotacaoXls/ajaxPorto (legado): portos e portos secos. */
    private static function port(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Porto::query()
                ->whereIn('tipo', ['p', 's'])
                ->where(fn ($q) => $q->where('nome', 'like', "{$search}%")->orWhere('uncode', $search))
                ->orderBy('nome')
                ->limit(30)
                ->get()
                ->mapWithKeys(fn (Porto $port) => [$port->getKey() => "{$port->nome} ({$port->uncode})"]))
            ->getOptionLabelUsing(fn ($value) => Porto::find($value)?->label);
    }
}
