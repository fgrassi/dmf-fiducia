<?php

namespace App\Filament\Resources\CotacoesSeguro\Pages;

use App\Filament\Resources\CotacoesSeguro\CotacaoSeguroResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCotacoesSeguro extends ListRecords
{
    protected static string $resource = CotacaoSeguroResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova cotação'),
        ];
    }
}
