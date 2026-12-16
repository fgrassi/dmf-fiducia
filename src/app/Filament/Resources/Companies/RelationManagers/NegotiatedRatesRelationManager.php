<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\CompanyRates\CompanyRateResource;
use Filament\Actions\CreateAction;

class NegotiatedRatesRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'negotiatedRates';

    protected static ?string $title = 'Taxas';

    protected static string $financeResource = CompanyRateResource::class;

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Incluir Nova Taxa Negociada');
    }
}
