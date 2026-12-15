<?php

namespace App\Filament\Resources\ExpenseAccounts\Pages;

use App\Filament\Resources\ExpenseAccounts\ExpenseAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageExpenseAccounts extends ManageRecords
{
    protected static string $resource = ExpenseAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova conta'),
        ];
    }
}
