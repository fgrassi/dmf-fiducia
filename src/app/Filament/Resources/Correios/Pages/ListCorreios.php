<?php

namespace App\Filament\Resources\Correios\Pages;

use App\Actions\Correio\CreateMailing;
use App\Filament\Resources\Correios\CorreioResource;
use App\Filament\Resources\Correios\Schemas\CorreioForm;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCorreios extends ListRecords
{
    protected static string $resource = CorreioResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('incluir')
                ->label('Incluir Novo Sedex')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Incluir Sedex')
                ->schema(CorreioForm::create())
                ->action(function (array $data, CreateMailing $create, Action $action) {
                    try {
                        $mailing = $create($data);
                    } catch (DomainException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title('Registro Adicionado com Sucesso')->success()->send();

                    return redirect(CorreioResource::getUrl('view', ['record' => $mailing]));
                }),
        ];
    }
}
