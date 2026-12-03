<?php

namespace App\Filament\Resources\CotacoesSeguro\Pages;

use App\Actions\CotacaoSeguro\SaveQuotation;
use App\Filament\Resources\CotacoesSeguro\CotacaoSeguroResource;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCotacaoSeguro extends CreateRecord
{
    protected static string $resource = CotacaoSeguroResource::class;

    protected static ?string $title = 'Nova cotação de seguro';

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
        return CotacaoSeguroResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
