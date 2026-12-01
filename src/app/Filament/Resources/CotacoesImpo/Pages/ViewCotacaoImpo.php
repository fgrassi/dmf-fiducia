<?php

namespace App\Filament\Resources\CotacoesImpo\Pages;

use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCotacaoImpo extends ViewRecord
{
    protected static string $resource = CotacaoImpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
