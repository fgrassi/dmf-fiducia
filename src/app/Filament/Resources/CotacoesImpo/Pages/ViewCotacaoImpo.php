<?php

namespace App\Filament\Resources\CotacoesImpo\Pages;

use App\Actions\CotacaoImpo\DuplicateQuotation;
use App\Actions\CotacaoImpo\GenerateQuotationPdf;
use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Filament\Resources\CotacoesImpo\Schemas\CotacaoImpoInfolist;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewCotacaoImpo extends ViewRecord
{
    protected static string $resource = CotacaoImpoResource::class;

    /** A observação do armador abre num pop-up ao abrir a cotação, quando o armador tem uma. */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (CotacaoImpoInfolist::carrierNote($this->getRecord())) {
            $this->defaultAction = 'observacaoArmador';
        }
    }

    public function observacaoArmadorAction(): Action
    {
        return CotacaoImpoInfolist::carrierNoteAction('observacaoArmador')
            ->record(fn () => $this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('gerarPdf')
                ->label('Gerar PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn () => $this->generatePdf()),
            Action::make('duplicar')
                ->label('Duplicar')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->action(fn () => $this->duplicate()),
            EditAction::make(),
        ];
    }

    private function duplicate(): void
    {
        $copy = app(DuplicateQuotation::class)($this->getRecord(), auth()->user());

        Notification::make()
            ->title('Registro duplicado com sucesso!')
            ->success()
            ->send();

        $this->redirect(CotacaoImpoResource::getUrl('view', ['record' => $copy]));
    }

    /** A página é recarregada porque a geração muda a lista de PDFs e, quando as matrizes mudaram, a aba das despesas. */
    private function generatePdf(): void
    {
        ['file' => $file, 'changes' => $changes] = app(GenerateQuotationPdf::class)($this->getRecord(), auth()->user());

        $notification = $file
            ? Notification::make()->title('PDF gerado')->success()
            : Notification::make()
                ->title('Não foi possível gerar o PDF!')
                ->body($this->review($changes))
                ->warning()
                ->persistent();
        $notification->send();

        $this->redirect(CotacaoImpoResource::getUrl('view', ['record' => $this->getRecord()]));
    }

    /** @param  array<string, list<string>>  $changes */
    private function review(array $changes): string
    {
        $body = 'Por favor revise as despesas abaixo, pois elas foram importadas/atualizadas a partir da Matriz';

        foreach ($changes as $equipment => $expenses) {
            $body .= '<br><br><strong>'.e($equipment).'</strong><br>'.implode('<br>', array_map('e', $expenses));
        }

        return $body;
    }
}
