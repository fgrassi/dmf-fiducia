<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Actions\AgentDirectory\AgentPdf;
use App\Filament\Resources\Agents\AgentResource;
use App\Filament\Resources\Agents\RelationManagers\NotesRelationManager;
use App\Models\Pessoa;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/** agente/show (legado): os dados do agente, o PDF "Dados do Agente" e o follow up. */
class ViewAgent extends ViewRecord
{
    protected static string $resource = AgentResource::class;

    protected static ?string $navigationLabel = 'Dados';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')
                ->label('Dados do Agente')
                ->icon('heroicon-o-document-arrow-down')
                ->action(fn (Pessoa $record) => app(AgentPdf::class)($record)),
        ];
    }

    protected function getAllRelationManagers(): array
    {
        return [NotesRelationManager::class];
    }
}
