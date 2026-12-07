<?php

namespace App\Filament\Resources\Correios\Pages;

use App\Actions\Correio\UpdateMailing;
use App\Filament\Resources\Correios\CorreioResource;
use App\Filament\Resources\Correios\Schemas\CorreioForm;
use App\Models\ControleCorreio;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewCorreio extends ViewRecord
{
    protected static string $resource = CorreioResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('editar')
                ->label('Editar')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->modalHeading('Editar Sedex')
                ->fillForm(fn (ControleCorreio $record) => $record->only(['destinatario', 'estados_id', 'num_sedex', 'data_envio', 'formulario', 'valor']))
                ->schema(CorreioForm::fields())
                ->action(function (array $data, ControleCorreio $record, UpdateMailing $update, Action $action) {
                    try {
                        $update($record, $data);
                    } catch (DomainException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title('Registro Atualizado com Sucesso')->success()->send();
                    $this->refreshFormData(['destinatario', 'estados_id', 'num_sedex', 'data_envio', 'formulario', 'valor']);
                }),
        ];
    }
}
