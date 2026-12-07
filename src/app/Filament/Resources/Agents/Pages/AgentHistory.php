<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Filament\Resources\Agents\AgentResource;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** agente/listHistoricoAgente e showHistoricoAgente (legado): o histórico do cadastro, do mais recente ao mais antigo. */
class AgentHistory extends ManageRelatedRecords
{
    protected static string $resource = AgentResource::class;

    protected static string $relationship = 'history';

    protected static ?string $title = 'Histórico';

    protected static ?string $navigationLabel = 'Histórico';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $modelLabel = 'histórico';

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('author.nome')
                    ->label('Autor'),
                TextEntry::make('assunto')
                    ->label('Evento'),
                TextEntry::make('historico')
                    ->label('Histórico')
                    ->html()
                    ->placeholder('-'),
                TextEntry::make('created_at')
                    ->label('Data')
                    ->dateTime('d/m/Y H:i:s'),
            ])
            ->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('historico_pessoa_id', 'desc')
            ->emptyStateHeading('Nenhum registro encontrado')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Data')
                    ->date('d/m/Y'),
                TextColumn::make('author.nome')
                    ->label('Autor'),
                TextColumn::make('assunto')
                    ->label('Evento'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
