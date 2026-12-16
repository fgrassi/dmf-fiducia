<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\FinancialContacts\FinancialContactResource;
use Filament\Actions\CreateAction;

class BillingContactsRelationManager extends ClientFinanceRelationManager
{
    protected static string $relationship = 'billingContacts';

    protected static ?string $title = 'Contatos de cobrança';

    protected static string $financeResource = FinancialContactResource::class;

    protected function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label('Adicionar Contato')
            ->mutateDataUsing(fn (array $data) => [...$data, 'created_at' => now(), 'created_by' => auth()->id()]);
    }
}
