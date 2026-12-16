<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\ClientBoletos\ClientBoletoResource;
use Filament\Actions\CreateAction;

class BoletoTermsRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'boletoTerms';

    protected static ?string $title = 'Boleto e prazo';

    protected static string $financeResource = ClientBoletoResource::class;

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Adicionar Negociação')
            // vale o primeiro cadastro do cliente: um segundo não teria efeito
            ->visible(fn () => ! $this->getOwnerRecord()->boletoTerms()->exists());
    }
}
