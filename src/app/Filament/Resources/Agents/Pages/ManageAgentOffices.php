<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Filament\Resources\Agents\AgentResource;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** agente/listEscritorios, addEscritorio, removeEscritorio e as edições na linha (legado): os escritórios do agente. */
class ManageAgentOffices extends ManageRelatedRecords
{
    protected static string $resource = AgentResource::class;

    protected static string $relationship = 'offices';

    protected static ?string $title = 'Escritórios';

    protected static ?string $navigationLabel = 'Escritórios';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?string $modelLabel = 'escritório';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nome')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255),
                TextInput::make('nif')
                    ->label('NIF')
                    ->maxLength(255)
                    ->dehydrateStateUsing(fn (?string $state) => $state ?? ''),
                Textarea::make('observacoes')
                    ->label('Endereço')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('escritorio_id', 'desc')
            ->paginated(false)
            ->emptyStateHeading('Nenhum registro encontrado')
            ->columns([
                TextColumn::make('nome')
                    ->label('Nome'),
                TextColumn::make('nif')
                    ->label('NIF'),
                TextColumn::make('observacoes')
                    ->label('Endereço')
                    ->wrap(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Adicionar escritório'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('Tem certeza que deseja remover este escritório?'),
            ]);
    }
}
