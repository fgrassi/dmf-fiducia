<?php

namespace App\Filament\Resources\CotacoesImpoAereo\Pages;

use App\Actions\CotacaoImpoAereo\SaveQuotation;
use App\Filament\Resources\CotacoesImpoAereo\CotacaoImpoAereoResource;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCotacaoImpoAereo extends CreateRecord
{
    protected static string $resource = CotacaoImpoAereoResource::class;

    protected static ?string $title = 'Nova cotação de importação aérea';

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(SaveQuotation::class)($data, auth()->user());
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }
    }

    protected function getRedirectUrl(): string
    {
        return CotacaoImpoAereoResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
