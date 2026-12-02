<?php

namespace App\Filament\Resources\CotacoesExpo\Pages;

use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCotacaoExpo extends ViewRecord
{
    protected static string $resource = CotacaoExpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
