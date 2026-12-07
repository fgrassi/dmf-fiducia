<?php

namespace App\Filament\Resources\AgentDirectory\Pages;

use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

/** agente/list2 + loadPaises (legado): a grade de países do diretório. */
class ListDirectoryCountries extends ListRecords
{
    protected static string $resource = AgentDirectoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('search')
                ->label('Buscar agente')
                ->icon('heroicon-o-magnifying-glass')
                ->color('gray')
                ->url(AgentDirectoryResource::getUrl('search')),
            AgentDirectoryResource::addAgentAction(),
        ];
    }
}
