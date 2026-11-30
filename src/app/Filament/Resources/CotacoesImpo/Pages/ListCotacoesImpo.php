<?php

namespace App\Filament\Resources\CotacoesImpo\Pages;

use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCotacoesImpo extends ListRecords
{
    protected static string $resource = CotacaoImpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova cotação'),
        ];
    }
}
