<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\FiduciaDescontos\FiduciaDescontoResource;
use Filament\Actions\CreateAction;

class FiduciaDiscountsRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'fiduciaDiscounts';

    protected static ?string $title = 'Desconto Fiducia';

    protected static string $financeResource = FiduciaDescontoResource::class;

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Adicionar Desconto');
    }
}
