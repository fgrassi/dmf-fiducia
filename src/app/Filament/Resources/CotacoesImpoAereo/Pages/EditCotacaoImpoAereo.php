<?php

namespace App\Filament\Resources\CotacoesImpoAereo\Pages;

use App\Actions\CotacaoImpoAereo\DuplicateQuotation;
use App\Actions\CotacaoImpoAereo\QuotationPdf;
use App\Actions\CotacaoImpoAereo\SaveQuotation;
use App\Filament\Resources\CotacoesImpoAereo\CotacaoImpoAereoResource;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EditCotacaoImpoAereo extends EditRecord
{
    protected static string $resource = CotacaoImpoAereoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('gerarPdf')
                ->label('Gerar PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn () => $this->pdf()),
            Action::make('duplicar')
                ->label('Duplicar')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->requiresConfirmation()
                ->action(fn () => $this->duplicate()),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(SaveQuotation::class)($data, auth()->user(), $record);
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }
    }

    private function pdf(): StreamedResponse
    {
        $pdf = app(QuotationPdf::class)->render($this->getRecord());

        return response()->streamDownload(fn () => print ($pdf->Output('', 'S')), "cotacao_impo_aereo_{$this->getRecord()->referencia}.pdf", ['Content-Type' => 'application/pdf']);
    }

    private function duplicate(): void
    {
        $copy = app(DuplicateQuotation::class)($this->getRecord(), auth()->user());

        Notification::make()
            ->title('Registro duplicado com sucesso!')
            ->success()
            ->send();

        $this->redirect(CotacaoImpoAereoResource::getUrl('edit', ['record' => $copy]));
    }
}
