<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\ClientExceptions\ClientExceptionResource;
use Filament\Actions\CreateAction;

class ChargeExceptionRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'chargeExceptions';

    protected static ?string $title = 'Exceção de cobrança';

    protected static string $financeResource = ClientExceptionResource::class;

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Marcar como exceção')
            ->mutateDataUsing(fn (array $data) => [...$data, 'created_at' => now(), 'created_by' => auth()->id()]);
    }
}
