<?php

namespace App\Filament\Resources\CotacoesExpo\Pages;

use App\Actions\CotacaoExpo\CreateQuotation;
use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCotacaoExpo extends CreateRecord
{
    protected static string $resource = CotacaoExpoResource::class;

    protected static ?string $title = 'Nova cotação de exportação';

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
        return CotacaoExpoResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
