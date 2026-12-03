<?php

namespace App\Filament\Resources\CotacoesImpoAereo\Pages;

use App\Filament\Resources\CotacoesImpoAereo\CotacaoImpoAereoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCotacoesImpoAereo extends ListRecords
{
    protected static string $resource = CotacaoImpoAereoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova cotação'),
        ];
    }
}
