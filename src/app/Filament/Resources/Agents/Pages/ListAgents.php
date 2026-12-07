<?php

namespace App\Filament\Resources\Agents\Pages;

use App\Filament\Resources\Agents\AgentResource;
use Filament\Resources\Pages\ListRecords;

class ListAgents extends ListRecords
{
    protected static string $resource = AgentResource::class;

    public static function canAccess(array $parameters = []): bool
    {
        return parent::canAccess($parameters) && AgentResource::isDirector();
    }
}
