<?php

namespace App\Filament\Resources\Agents\RelationManagers;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** agente/listFollow, saveObservacao e deleteObservacao (legado): o follow up do agente. */
class NotesRelationManager extends RelationManager
{
    protected static string $relationship = 'agentNotes';

    protected static ?string $title = 'Follow Up';

    protected static ?string $modelLabel = 'follow up';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('observacao')
                    ->label('Observação')
                    ->rows(7)
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('agente_observacao_id')
            ->paginated(false)
            ->emptyStateHeading('Nenhum registro encontrado.')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Data')
                    ->dateTime('d/m/Y H:i'),
                TextColumn::make('author.nome')
                    ->label('Usuário'),
                TextColumn::make('observacao')
                    ->label('Observação')
                    ->formatStateUsing(fn (?string $state) => nl2br(e($state)))
                    ->html()
                    ->wrap(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar')
                    ->mutateDataUsing(fn (array $data) => [...$data, 'created_at' => now(), 'created_by' => auth()->id()]),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->modalHeading('Tem certeza que deseja excluir esse Follow Up?'),
            ]);
    }
}
