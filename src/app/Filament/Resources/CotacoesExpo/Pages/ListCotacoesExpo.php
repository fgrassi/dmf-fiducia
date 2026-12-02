<?php

namespace App\Filament\Resources\CotacoesExpo\Pages;

use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCotacoesExpo extends ListRecords
{
    protected static string $resource = CotacaoExpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova cotação'),
        ];
    }
}
