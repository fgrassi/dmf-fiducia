<?php

namespace App\Filament\Resources\AgentDirectory\Tables;

use App\Actions\AgentDirectory\SaveDirectoryAgent;
use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\Agents\AgentResource;
use App\Filament\Support\DecimalInput;
use App\Models\AgentePais;
use App\Models\Pais;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * agente/showAgentePais e listAgentes (legado): os agentes de um país, ou de todos na busca. Editar, restringir e remover
 * são só do diretor.
 */
class DirectoryAgentsTable
{
    /** @param  Pais|null  $country  null: busca em todos os países */
    public static function configure(Table $table, ?Pais $country = null): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->visibleTo(auth()->user())
                ->with(['agent', 'country'])
                ->addSelect(['network_nome' => DB::table('network as n')
                    ->join('pessoa as p', 'p.network_id', '=', 'n.network_id')
                    ->whereColumn('p.pessoa_id', 'agente_pais.agente_id')
                    ->select('n.nome')
                    ->limit(1)]))
            ->defaultSort(fn (Builder $query) => $country
                ? $query->orderBy('ordem')
                : $query->orderBy(Pais::select('nome')->whereColumn('paises_id', 'agente_pais.pais_id'))->orderBy('ordem'))
            ->contentGrid([
                'md' => 2,
                'xl' => 3,
            ])
            ->columns([
                Stack::make([
                    TextColumn::make('ordem')
                        ->formatStateUsing(fn ($state) => $state.'º')
                        ->badge()
                        ->visible($country !== null),
                    TextColumn::make('country.nome')
                        ->badge()
                        ->visible($country === null),
                    TextColumn::make('agent.nome')
                        ->wrap()
                        ->weight(FontWeight::Bold)
                        ->searchable()
                        ->url(fn (AgentePais $record) => AgentResource::getUrl('view', ['record' => $record->agente_id]))
                        ->openUrlInNewTab(),
                    TextColumn::make('restricao')
                        ->badge()
                        ->formatStateUsing(fn ($state) => $state ? 'Restrito' : 'Liberado')
                        ->color(fn ($state) => $state ? 'danger' : 'success')
                        ->visible(fn () => AgentDirectoryResource::isDirector()),
                    TextColumn::make('impor_expor')
                        ->formatStateUsing(fn (?string $state) => 'Embarques de: '.(AgentePais::operations()[$state] ?? 'Não Definido')),
                    TextColumn::make('restricao_exw')
                        ->formatStateUsing(fn (?string $state, AgentePais $record) => 'Restrição EXW: '.($state === 's'
                            ? 'Com restrição'.($record->valor_restricao_exw ? ' ('.number_format((float) $record->valor_restricao_exw, 2, ',', '.').')' : '')
                            : 'Sem restrição'))
                        ->visible(fn () => auth()->user()?->hasLegacyCredential(['director', 'export'])),
                    TextColumn::make('agent.usar_bl_agente')
                        ->formatStateUsing(fn ($state) => 'Usar BL do Agente: '.($state ? 'Sim' : 'Não'))
                        ->visible($country?->getKey() === AgentePais::USA),
                    TextColumn::make('network_nome')
                        ->prefix('Network: '),
                    TextColumn::make('obs')
                        ->wrap()
                        ->color('gray')
                        ->placeholder('Sem observações'),
                ])->space(2),
            ])
            ->recordActions([
                self::editAction(),
                Action::make('restriction')
                    ->label(fn (AgentePais $record) => $record->restricao ? 'Remover restrição' : 'Restringir')
                    ->icon('heroicon-o-no-symbol')
                    ->color('warning')
                    ->visible(fn () => AgentDirectoryResource::isDirector())
                    ->action(fn (AgentePais $record) => $record->update(['restricao' => $record->restricao ? 0 : 1])),
                Action::make('remove')
                    ->label('Remover')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Tem certeza que deseja remover o agente deste país?')
                    ->visible(fn () => AgentDirectoryResource::isDirector())
                    ->action(fn (AgentePais $record) => AgentePais::where('pais_id', $record->pais_id)->where('agente_id', $record->agente_id)->delete()),
            ]);
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->label('Editar')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn () => AgentDirectoryResource::isDirector())
            ->fillForm(fn (AgentePais $record) => [
                'nome' => $record->agent?->nome,
                'ordem' => $record->ordem,
                'impor_expor' => $record->impor_expor,
                'restricao_exw' => $record->restricao_exw === 's',
                'valor_restricao_exw' => $record->valor_restricao_exw,
                'usar_bl_agente' => (bool) $record->agent?->usar_bl_agente,
                'obs' => $record->obs,
            ])
            ->schema([
                TextInput::make('nome')
                    ->label('Nome do agente')
                    ->required()
                    ->maxLength(255),
                TextInput::make('ordem')
                    ->label('Ordem')
                    ->integer(),
                Select::make('impor_expor')
                    ->label('Embarques de')
                    ->options(AgentePais::operations())
                    ->placeholder('Não Definido'),
                Toggle::make('restricao_exw')
                    ->label('Restrição EXW'),
                DecimalInput::make('valor_restricao_exw')
                    ->label('Valor Restrição')
                    ->step(0.01),
                Toggle::make('usar_bl_agente')
                    ->label('Usar BL do Agente')
                    ->visible(fn (AgentePais $record) => (int) $record->pais_id === AgentePais::USA),
                Textarea::make('obs')
                    ->label('Observação'),
            ])
            ->action(fn (AgentePais $record, array $data) => app(SaveDirectoryAgent::class)($record, $data, (int) auth()->id()));
    }
}
