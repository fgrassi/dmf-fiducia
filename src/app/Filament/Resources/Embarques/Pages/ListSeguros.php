<?php

namespace App\Filament\Resources\Embarques\Pages;

use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Filament\Resources\Embarques\Tables\InsuranceBookingsTable;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** Lista de Seguros (seguro/list do legado): lista própria das reservas de seguro, com as colunas do legado. */
class ListSeguros extends ListRecords
{
    protected static string $resource = EmbarqueResource::class;

    protected static ?string $title = 'Lista de Seguros';

    /** seguro/create (legado): o seguro avulso. O vinculado nasce junto com a importação marítima. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('novoSeguro')
                ->label('Novo seguro')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn () => auth()->user()->onlyOperation() !== 'e')
                ->url(EmbarqueResource::getUrl('create', ['operacao' => 'i', 'tipo' => 's'])),
        ];
    }

    public function table(Table $table): Table
    {
        return InsuranceBookingsTable::configure($table);
    }
}
