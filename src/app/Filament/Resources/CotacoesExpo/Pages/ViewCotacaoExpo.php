<?php

namespace App\Filament\Resources\CotacoesExpo\Pages;

use App\Actions\CotacaoExpo\DeleteQuotation;
use App\Actions\CotacaoExpo\DuplicateQuotation;
use App\Actions\CotacaoExpo\FinishQuotation;
use App\Actions\CotacaoExpo\QuotationPdf;
use App\Actions\CotacaoExpo\RegisterFollowUp;
use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use App\Models\CotacaoExpo;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TCPDF;

class ViewCotacaoExpo extends ViewRecord
{
    protected static string $resource = CotacaoExpoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('excluir')
                ->label('Excluir')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Tem certeza que deseja excluir este item?')
                ->action(fn (Action $action) => $this->attempt($action, function () {
                    app(DeleteQuotation::class)($this->getRecord());

                    Notification::make()
                        ->title('Registro excluído com sucesso!')
                        ->success()
                        ->send();

                    $this->redirect(CotacaoExpoResource::getUrl('index'));
                })),
            Action::make('gerarPdf')
                ->label('Gerar PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn (CotacaoExpo $record) => $this->download(app(QuotationPdf::class)->render($record), $record)),
            Action::make('espelho')
                ->label('Espelho')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->action(fn (CotacaoExpo $record) => $this->download(app(QuotationPdf::class)->mirror($record), $record, 'espelho_')),
            Action::make('duplicar')
                ->label('Duplicar')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                // Duplicar a cotação de outra pessoa pergunta quem fica como responsável pela cópia.
                ->modalHeading('Você será o responsável por essa nova cotação?')
                ->schema(fn (CotacaoExpo $record) => (int) $record->created_by === (int) auth()->id() ? [] : [
                    Radio::make('responsavel')
                        ->hiddenLabel()
                        ->options(['me' => 'Sim', 'owner' => 'Não, mantenha o responsável atual.'])
                        ->default('me')
                        ->required(),
                ])
                ->action(fn (array $data) => $this->duplicate(($data['responsavel'] ?? 'me') === 'owner')),
            $this->textAction('followUp', 'Follow up', 'heroicon-o-pencil-square', RegisterFollowUp::class, 'Follow up registrado com sucesso.'),
            $this->textAction('finalizar', 'Finalizar', 'heroicon-o-flag', FinishQuotation::class, 'Cotação finalizada com sucesso.')
                ->color('danger')
                ->visible(fn (CotacaoExpo $record) => (int) $record->status === CotacaoExpo::CREATED),
            EditAction::make(),
        ];
    }

    /** Ação com um texto obrigatório, que o legado pedia numa janela (finalizar e follow up). */
    private function textAction(string $name, string $label, string $icon, string $action, string $success): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color('gray')
            ->modalHeading($label)
            ->schema([
                Textarea::make('texto')
                    ->label($name === 'finalizar' ? 'Justificativa' : 'Follow up')
                    ->required()
                    ->rows(4),
            ])
            ->action(fn (array $data, Action $modal) => $this->attempt($modal, function () use ($action, $data, $success) {
                app($action)($this->getRecord(), $data['texto'], auth()->user());

                Notification::make()
                    ->title($success)
                    ->success()
                    ->send();
            }));
    }

    private function download(TCPDF $pdf, CotacaoExpo $quotation, string $prefix = ''): StreamedResponse
    {
        return response()->streamDownload(
            fn () => print ($pdf->Output('', 'S')),
            $prefix.str_replace(['/', '\\'], '-', (string) $quotation->referencia).'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    private function duplicate(bool $keepOwner): void
    {
        $quotation = $this->getRecord();
        $copy = app(DuplicateQuotation::class)($quotation, $keepOwner ? (int) $quotation->created_by : (int) auth()->id());

        Notification::make()
            ->title('Registro duplicado com sucesso!')
            ->success()
            ->send();

        $this->redirect(CotacaoExpoResource::getUrl('view', ['record' => $copy]));
    }

    /** A recusa da regra aparece como aviso e a ação para sem fechar a janela. */
    private function attempt(Action $action, Closure $run): void
    {
        try {
            $run();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            $action->halt();
        }
    }
}
