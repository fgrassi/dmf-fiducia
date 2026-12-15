<?php

namespace App\Filament\Resources\ExpenseCategories\Pages;

use App\Actions\Expenses\ExportExpenseCategories;
use App\Filament\Resources\ExpenseCategories\ExpenseCategoryResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageExpenseCategories extends ManageRecords
{
    protected static string $resource = ExpenseCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportXls')
                ->label('Exportar XLS')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->action(fn (ExportExpenseCategories $export) => $export()),
            CreateAction::make()
                ->label('Novo'),
        ];
    }
}
