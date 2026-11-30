<?php

namespace App\Filament\Resources\CotacoesImpo\Pages;

use App\Actions\CotacaoImpo\CreateQuotation;
use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCotacaoImpo extends CreateRecord
{
    protected static string $resource = CotacaoImpoResource::class;

    protected static ?string $title = 'Nova cotação de importação';

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(CreateQuotation::class)($data, auth()->user());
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
        return CotacaoImpoResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
