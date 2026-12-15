<?php

namespace App\Filament\Resources\Embarques\Pages;

use App\Actions\Booking\ChangeStatus;
use App\Actions\Booking\Creation\QuotationPrefill;
use App\Actions\Booking\DeleteBooking;
use App\Actions\Booking\Documents\BillingInstructionPdf;
use App\Actions\Booking\Documents\BookingConfirmationPdf;
use App\Actions\Booking\Documents\BookingCoverPdf;
use App\Actions\Booking\Documents\ExpenseStatement;
use App\Actions\Booking\Documents\ExpenseStatementPdf;
use App\Actions\Booking\DuplicateBooking;
use App\Actions\Booking\ExportQuotationReferences;
use App\Actions\Booking\Favorites;
use App\Actions\Booking\ImportQuotationCosts;
use App\Actions\Booking\MarkPriority;
use App\Actions\Booking\Quotation\LinkQuotation;
use App\Actions\Booking\Quotation\UnlinkExportQuotation;
use App\Actions\Booking\ReleaseShipment;
use App\Actions\Booking\RemoveSpecialInstruction;
use App\Actions\Booking\ShippingInstruction\ShippingInstructionPdf;
use App\Actions\Booking\Tracking\SendBookingMade;
use App\Actions\Booking\Tracking\SendDeadlineUpdate;
use App\Actions\Booking\UpdateEtd;
use App\Actions\Seguro\AllowInsuranceCharge;
use App\Actions\Seguro\LinkInsuranceQuotation;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Filament\Resources\Embarques\Schemas\EmbarqueForm;
use App\Filament\Support\DraftLinkAction;
use App\Models\Embarque;
use Carbon\Carbon;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

class ViewEmbarque extends ViewRecord
{
    protected static string $resource = EmbarqueResource::class;

    /** Resumo e relações (despesas, comissões...) viram abas no topo, em vez de empilhadas. */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Resumo';
    }

    /** Grupos que viram submenu (abas internas) em vez de ter os relation managers empilhados na mesma aba. */
    private const SUBMENU_GROUPS = ['Notas', 'Confirmação', 'Demurrage e Detention', 'Programação', 'AMS', 'Histórico'];

    public function getRelationManagerTabComponent(string|int $key): ?Tab
    {
        $tab = parent::getRelationManagerTabComponent($key);
        $group = $this->getCachedRelationManagers()[$key] ?? null;

        if (! $tab || ! $group instanceof RelationGroup || ! in_array($group->getLabel(), self::SUBMENU_GROUPS, true)) {
            return $tab;
        }

        return $tab->schema(fn (): array => [
            Tabs::make()
                ->contained(false)
                ->tabs(collect($group->getManagers())
                    ->map(fn (string $manager): Tab => $manager::getTabComponent($this->getRecord(), static::class)
                        ->schema([
                            Livewire::make($manager, [...$this->getRelationManagerLivewireData(), ...$manager::getDefaultProperties()])
                                ->key($manager),
                        ]))
                    ->all()),
        ]);
    }

    /** Os avisos do alto da reserva: a prioridade e a caixa em que o processo está arquivado. */
    public function getSubheading(): ?string
    {
        $booking = $this->getRecord();
        $boxes = $booking->archiveBoxes();

        return implode(' · ', array_filter([
            (int) $booking->flag_prioritario === 1 ? 'Embarque prioritário' : null,
            $boxes === [] ? null : 'O processo está arquivado na caixa: '.implode(', ', $boxes),
        ])) ?: null;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->favoriteAction(),
            EditAction::make()
                ->label('Editar')
                ->icon(Heroicon::OutlinedPencilSquare),
            ActionGroup::make([
                $this->confirmationAction(),
                Action::make('capaProcesso')
                    ->label('Capa do processo')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (Embarque $record) => BookingCoverPdf::allows($record))
                    ->action(fn (Embarque $record) => app(BookingCoverPdf::class)($record)),
                $this->shippingInstructionAction(),
                DraftLinkAction::make('linkBlOnline')
                    ->visible(fn (Embarque $record) => $record->impor_expor === 'e' && $record->tipo_embarque !== 'a'),
                Action::make('instrucaoCobranca')
                    ->label('Instrução de cobrança')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn (Embarque $record) => app(BillingInstructionPdf::class)($record)),
                $this->statementAction('valoresCompra', 'Valores de compra', ExpenseStatement::PURCHASE),
                $this->statementAction('valoresDespesa', 'Valores de despesa', ExpenseStatement::SALE),
                $this->statementAction('valoresDocumentacao', 'Valores de despesa (documentação)', ExpenseStatement::DOCUMENTATION)
                    ->visible(fn (Embarque $record) => $record->tipo_embarque === 'm'),
            ])
                ->label('Documentos')
                ->icon(Heroicon::OutlinedDocumentText)
                ->button(),
            ActionGroup::make([
                $this->bookingMadeAction(),
                $this->deadlineUpdateAction(),
            ])
                ->label('E-mails')
                ->icon(Heroicon::OutlinedEnvelope)
                ->button(),
            ActionGroup::make([
                $this->statusAction('reativar', 'Reativar reserva', ChangeStatus::OPEN, Heroicon::OutlinedPlayCircle)
                    ->visible(fn (Embarque $record) => $record->finalizado === ChangeStatus::SUSPENDED),
                $this->statusAction('suspender', 'Suspender reserva', ChangeStatus::SUSPENDED, Heroicon::OutlinedPauseCircle)
                    ->visible(fn (Embarque $record) => $record->finalizado !== ChangeStatus::CANCELLED && $record->impor_expor === 'e' && $record->tipo_embarque === 'm'),
                $this->statusAction('cancelar', 'Cancelar reserva', ChangeStatus::CANCELLED, Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (Embarque $record) => $record->finalizado !== ChangeStatus::CANCELLED),
                $this->etdAction(),
                $this->priorityAction(),
                $this->removeSpecialInstructionAction(),
                $this->quotationAction(),
                $this->unlinkQuotationAction(),
                $this->releaseAction(),
                $this->linkQuotationAction(),
                $this->allowInsuranceChargeAction(),
                $this->duplicateAction(),
                $this->deleteAction(),
            ])
                ->label('Reserva')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->button(),
        ];
    }

    /** removerInstrucaoEspecial (legado): incluir e alterar ficam na edição. */
    private function removeSpecialInstructionAction(): Action
    {
        return Action::make('removerInstrucaoEspecial')
            ->label('Remover instrução especial')
            ->icon(Heroicon::OutlinedTrash)
            ->visible(fn (Embarque $record) => RemoveSpecialInstruction::allows($record, auth()->user()))
            ->modalHeading('Remover instrução especial')
            ->modalDescription(fn (Embarque $record) => $record->specialInstruction()?->instrucao)
            ->modalSubmitActionLabel('Remover')
            ->schema([
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->helperText('Fica registrada na rastreabilidade da reserva.')
                    ->required()
                    ->rows(3),
            ])
            ->action(function (Embarque $record, array $data) {
                try {
                    app(RemoveSpecialInstruction::class)($record, $data['justificativa'], auth()->user());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title('Instrução especial removida')->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $record]));
            });
    }

    /** A estrela da reserva (booking/_favorito do legado): favorita para quem clicou. */
    private function favoriteAction(): Action
    {
        $favorite = fn (Embarque $record) => app(Favorites::class)->has($record, auth()->user());

        return Action::make('favorito')
            ->label(fn (Embarque $record) => $favorite($record) ? 'Remover dos favoritos' : 'Adicionar aos favoritos')
            ->icon(fn (Embarque $record) => $favorite($record) ? Heroicon::Star : Heroicon::OutlinedStar)
            ->color(fn (Embarque $record) => $favorite($record) ? 'warning' : 'gray')
            ->iconButton()
            ->tooltip(fn (Embarque $record) => $favorite($record) ? 'Remover dos favoritos' : 'Adicionar aos favoritos')
            ->action(function (Embarque $record) use ($favorite) {
                $remove = $favorite($record);
                $remove ? app(Favorites::class)->remove($record, auth()->user()) : app(Favorites::class)->add($record, auth()->user());

                Notification::make()->title($remove ? 'Removido dos favoritos' : 'Adicionado aos favoritos')->success()->send();
            });
    }

    /** common/addPrioritario (legado): só a importação, e sem volta. */
    private function priorityAction(): Action
    {
        return Action::make('definirPrioritario')
            ->label('Definir como prioritário')
            ->icon(Heroicon::OutlinedFlag)
            ->visible(fn (Embarque $record) => MarkPriority::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalDescription('Tem certeza que deseja definir esse embarque como prioritário? Não há como desfazer.')
            ->action(function (Embarque $record) {
                try {
                    app(MarkPriority::class)($record, auth()->user());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title('Embarque definido como prioritário')->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $record]));
            });
    }

    /** enviaBookingMade (legado): "Booking Made" na exportação, "Enviar Programação" na importação. */
    private function bookingMadeAction(): Action
    {
        $label = fn (Embarque $record) => $record->impor_expor === 'e' ? 'Booking Made' : 'Enviar programação';

        return Action::make('bookingMade')
            ->label($label)
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(fn (Embarque $record) => SendBookingMade::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalHeading($label)
            ->modalDescription(function (Embarque $record) {
                $missing = app(SendBookingMade::class)->missing($record);

                return $missing === []
                    ? $this->recipientsDescription(app(SendBookingMade::class)->recipients($record))
                    : 'É necessário informar na reserva: '.implode(', ', $missing).'.';
            })
            ->modalSubmitActionLabel('Enviar')
            ->action(fn (Embarque $record) => $this->sendMessage(fn () => app(SendBookingMade::class)($record, auth()->user()), $record));
    }

    /** enviaDeadlineUpdate (legado): só na exportação marítima. */
    private function deadlineUpdateAction(): Action
    {
        return Action::make('deadlineUpdate')
            ->label('Deadline Update')
            ->icon(Heroicon::OutlinedClock)
            ->visible(fn (Embarque $record) => SendDeadlineUpdate::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalHeading('Enviar Deadline Update')
            ->modalDescription(fn (Embarque $record) => $this->recipientsDescription(app(SendDeadlineUpdate::class)->recipients($record)).' Com cópia ao draft e à exportação.')
            ->modalSubmitActionLabel('Enviar')
            ->action(fn (Embarque $record) => $this->sendMessage(fn () => app(SendDeadlineUpdate::class)($record, auth()->user()), $record));
    }

    /** @param  list<string>  $emails */
    private function recipientsDescription(array $emails): string
    {
        return $emails === []
            ? 'Nenhum contato com e-mail válido para receber.'
            : 'A mensagem vai para o rastreamento e para: '.implode(', ', $emails).'.';
    }

    /** @param  Closure(): bool  $send */
    private function sendMessage(Closure $send, Embarque $booking): void
    {
        try {
            $sent = $send();
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->persistent()->send();

            return;
        }

        $sent
            ? Notification::make()->title('Rastreamento gravado e enviado.')->success()->send()
            : Notification::make()->title('A mensagem foi gravada no rastreamento, mas o envio falhou para algum contato.')->warning()->persistent()->send();

        $this->redirect(EmbarqueResource::getUrl('view', ['record' => $booking]));
    }

    /** booking/downloadPdf (legado): "Confirmação Reserva", como confirmação ou como alteração. */
    private function confirmationAction(): Action
    {
        return Action::make('confirmacaoReserva')
            ->label('Confirmação de reserva')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (Embarque $record) => BookingConfirmationPdf::allows($record))
            ->modalHeading('Confirmação de reserva')
            ->modalSubmitActionLabel('Gerar PDF')
            ->schema([
                Select::make('tipo')
                    ->label('Tipo')
                    ->options([BookingConfirmationPdf::CONFIRMATION => 'Confirmação', BookingConfirmationPdf::UPDATE => 'Alteração'])
                    ->default(BookingConfirmationPdf::CONFIRMATION)
                    ->required()
                    ->selectablePlaceholder(false),
            ])
            ->action(fn (Embarque $record, array $data) => app(BookingConfirmationPdf::class)($record, $data['tipo']));
    }

    /** booking/shippingInstruction (legado): o mesmo PDF que segue no envio ao agente. */
    private function shippingInstructionAction(): Action
    {
        return Action::make('shippingInstruction')
            ->label('Shipping Instruction')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (Embarque $record) => in_array($record->tipo_embarque, ['m', 'a'], true) && $record->finalizado !== ChangeStatus::CANCELLED)
            ->action(function (Embarque $record) {
                $pdf = app(ShippingInstructionPdf::class)->render($record);

                return response()->streamDownload(
                    fn () => print ($pdf->Output('', 'S')),
                    'si_'.str_replace(['/', '\\'], '-', (string) $record->booking).'.pdf',
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    /** booking/duplicar e duplicarExpo (legado): abre a cópia. */
    private function duplicateAction(): Action
    {
        return Action::make('duplicar')
            ->label('Duplicar reserva')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->visible(fn (Embarque $record) => DuplicateBooking::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalHeading('Duplicar reserva')
            ->modalDescription('A cópia leva os dados e as despesas da reserva. Mercadorias, contatos e BLs não são copiados.')
            ->schema(fn (Embarque $record): array => DuplicateBooking::asksFreightInvoice($record)
                ? (new EmbarqueForm('e', 'm'))->freightInvoice(answerRequired: true)
                : [])
            ->action(function (Embarque $record, array $data) {
                try {
                    $copy = app(DuplicateBooking::class)($record, auth()->user(), $data);
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title("Reserva duplicada: {$copy->booking}")->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $copy]));
            });
    }

    /** booking/delete (legado): só para erro de cadastro. Vale também para reserva cancelada. */
    private function deleteAction(): Action
    {
        return Action::make('excluir')
            ->label('Excluir reserva')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (Embarque $record) => DeleteBooking::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalHeading('Excluir reserva')
            ->modalDescription('Reservas só devem ser excluídas por erro de cadastro: prefira cancelar. Esta ação não pode ser desfeita.')
            ->modalSubmitActionLabel('Sim, excluir')
            ->schema([
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->helperText('Vai no e-mail de aviso da exclusão.')
                    ->required()
                    ->rows(4),
            ])
            ->action(function (Embarque $record, array $data) {
                try {
                    app(DeleteBooking::class)($record, $data['justificativa'], auth()->user());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->persistent()->send();
                }

                Notification::make()->title('Reserva excluída')->success()->send();

                $this->redirect(EmbarqueResource::getUrl($record->tipo_embarque === 's' ? 'seguros' : 'index'));
            });
    }

    /** cancelarEmbarque, suspenderEmbarque e removerPendencia (legado): exigem justificativa, que vai para o rastreamento. */
    private function statusAction(string $name, string $label, string $status, Heroicon $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->modalHeading($label)
            ->schema([
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->helperText('Fica registrada na rastreabilidade da reserva.')
                    ->required()
                    ->rows(4),
            ])
            ->action(function (Embarque $record, array $data) use ($status, $label) {
                try {
                    app(ChangeStatus::class)($record, $status, $data['justificativa'], auth()->id());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title("{$label}: feito")->success()->send();
            });
    }

    /** atualizarEtd (legado): o ETA acompanha, mantendo o transit time. Some depois da confirmação de embarque. */
    private function etdAction(): Action
    {
        return Action::make('atualizarEtd')
            ->label('Atualizar ETD')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (Embarque $record) => $record->finalizado !== ChangeStatus::CANCELLED && ! $record->departureConfirmations()->exists())
            ->fillForm(fn (Embarque $record): array => ['etd' => $record->saida_prevista])
            ->schema([
                DatePicker::make('etd')
                    ->label('Saída prevista (ETD)')
                    ->required(),
            ])
            ->action(function (Embarque $record, array $data) {
                try {
                    app(UpdateEtd::class)($record, Carbon::parse($data['etd']), auth()->id());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title('ETD atualizado')->success()->send();
            });
    }

    /** liberaEmbarque (legado): só a credencial lib_emb dá baixa. */
    private function releaseAction(): Action
    {
        return Action::make('liberarEmbarque')
            ->label('Liberar embarque')
            ->icon(Heroicon::OutlinedLockOpen)
            ->requiresConfirmation()
            ->visible(fn (Embarque $record) => auth()->user()->hasLegacyCredential('lib_emb') && $record->hasPendingRelease())
            ->action(function (Embarque $record) {
                app(ReleaseShipment::class)($record->getKey(), auth()->id());

                Notification::make()->title('Embarque liberado')->success()->send();
            });
    }

    /** atualizaCotacaoImpo, atualizaCotacaoImpoAereo e atualizaCotacaoExpo (legado): some depois da primeira cobrança. */
    private function quotationAction(): Action
    {
        return Action::make('vincularCotacao')
            ->label('Vincular cotação')
            ->icon(Heroicon::OutlinedLink)
            ->visible(fn (Embarque $record) => LinkQuotation::allows($record, auth()->user()))
            ->modalHeading('Vincular cotação')
            ->modalDescription(fn (Embarque $record) => $this->quotationEffects($record))
            ->modalSubmitActionLabel('Vincular')
            ->schema(fn (Embarque $record): array => [
                Select::make('cotacao_id')
                    ->label('Cotação')
                    ->required()
                    ->live()
                    ->searchable()
                    ->helperText($record->impor_expor === 'e' ? 'Busque pelo número da cotação.' : 'Busque pela referência.')
                    ->options(fn () => $this->quotationOptions($record))
                    ->getSearchResultsUsing(fn (string $search) => $this->quotationOptions($record, $search))
                    ->getOptionLabelUsing(fn ($value) => app(LinkQuotation::class)->reference($record, (int) $value)),
                TextEntry::make('porto_diferente')
                    ->hiddenLabel()
                    ->color('danger')
                    ->state(fn (Get $get) => $this->portDifference($record, $get('cotacao_id')))
                    ->visible(fn (Get $get) => $this->portDifference($record, $get('cotacao_id')) !== null),
                Textarea::make('justificativa')
                    ->label('Justificativa para vincular com porto diferente')
                    ->required()
                    ->rows(3)
                    ->visible(fn (Get $get) => $record->impor_expor === 'i' && $this->portDifference($record, $get('cotacao_id')) !== null),
            ])
            ->action(function (Embarque $record, array $data) {
                try {
                    app(LinkQuotation::class)($record, (int) $data['cotacao_id'], auth()->user(), $data['justificativa'] ?? null);
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->persistent()->send();
                }

                Notification::make()->title('Cotação vinculada. Confira as despesas da reserva.')->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $record]));
            });
    }

    /** removeCotacaoExpo (legado): só a exportação desvincula. */
    private function unlinkQuotationAction(): Action
    {
        return Action::make('desvincularCotacao')
            ->label('Desvincular cotação')
            ->icon(Heroicon::OutlinedLinkSlash)
            ->visible(fn (Embarque $record) => UnlinkExportQuotation::allows($record, auth()->user()))
            ->requiresConfirmation()
            ->modalDescription('Os dados e as despesas que vieram da cotação continuam na reserva.')
            ->action(function (Embarque $record) {
                try {
                    app(UnlinkExportQuotation::class)($record, auth()->user());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title('Cotação desvinculada')->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $record]));
            });
    }

    /** O que o vínculo muda, com o aviso dos documentos que usam as despesas que a importação apaga. */
    private function quotationEffects(Embarque $booking): string
    {
        if ($booking->impor_expor === 'e') {
            return 'Atualiza armador, free time, validade, vendedor, portos, transbordo, responsável, place of receipt e destino final. As despesas da cotação são atualizadas ou incluídas.';
        }

        $fields = $booking->tipo_embarque === 'a'
            ? 'cia aérea, agente, validade, vendedor, portos e via'
            : 'armador, coloader, agente, incoterm, free time, validade, vendedor, portos e transbordo';

        return trim("Atualiza {$fields}. Todas as despesas da reserva são apagadas e recriadas a partir da cotação. ".app(ImportQuotationCosts::class)->warning($booking));
    }

    private function portDifference(Embarque $booking, int|string|null $quotationId): ?string
    {
        return $quotationId ? app(LinkQuotation::class)->portDifference($booking, (int) $quotationId) : null;
    }

    /** A importação busca pela referência; a de exportação não é gravada, então busca pelo número. @return array<int, string> */
    private function quotationOptions(Embarque $booking, ?string $search = null): array
    {
        [$table, $column] = QuotationPrefill::source($booking->impor_expor, $booking->tipo_embarque);
        $export = $booking->impor_expor === 'e';

        $ids = DB::table($table)
            ->when(filled($search), fn ($query) => $export
                ? $query->where($column, (int) preg_replace('/\D/', '', $search))
                : $query->where('referencia', 'like', "%{$search}%"))
            ->orderByDesc($column)
            ->limit(30)
            ->pluck($export ? $column : 'referencia', $column);

        $references = $export ? app(ExportQuotationReferences::class)($ids->keys()->all()) : $ids->all();

        return $ids->keys()
            ->mapWithKeys(fn (int $id) => [$id => ($references[$id] ?? null) ?: "Cotação {$id}"])
            ->all();
    }

    /** seguro/atualizaCotacaoSeguro (legado): some depois da primeira cobrança. */
    private function linkQuotationAction(): Action
    {
        $options = fn (?string $search = null) => DB::table('cotacao_seguro')
            ->when($search, fn ($query) => $query->where('referencia', 'like', "%{$search}%"))
            ->orderByDesc('cotacao_seguro_id')
            ->limit(30)
            ->pluck('referencia', 'cotacao_seguro_id')
            ->map(fn (?string $reference, int $id) => $reference ?: "Cotação {$id}")
            ->all();

        return Action::make('vincularCotacaoSeguro')
            ->label('Vincular cotação de seguro')
            ->icon(Heroicon::OutlinedLink)
            ->visible(fn (Embarque $record) => LinkInsuranceQuotation::allows($record, auth()->user()))
            ->modalHeading('Vincular cotação de seguro')
            ->modalDescription('Serão atualizados: vendedor, origem, destino, observações e os valores e moedas de fatura, frete e despesas. O custo é importado pela aba Despesas.')
            ->schema([
                Select::make('cotacao_seguro_id')
                    ->label('Cotação')
                    ->required()
                    ->searchable()
                    ->options(fn () => $options())
                    ->getSearchResultsUsing(fn (string $search) => $options($search)),
            ])
            ->action(function (Embarque $record, array $data) {
                try {
                    app(LinkInsuranceQuotation::class)($record, (int) $data['cotacao_seguro_id'], auth()->user());
                } catch (DomainException $e) {
                    return Notification::make()->title($e->getMessage())->danger()->send();
                }

                Notification::make()->title('Cotação vinculada à reserva')->success()->send();

                $this->redirect(EmbarqueResource::getUrl('view', ['record' => $record]));
            });
    }

    /** seguro/confirmaFinanceiro (legado): habilita o seguro para a geração da cobrança. Some depois de habilitado. */
    private function allowInsuranceChargeAction(): Action
    {
        return Action::make('permitirCobranca')
            ->label('Permitir cobrança')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->requiresConfirmation()
            ->visible(fn (Embarque $record) => $record->tipo_embarque === 's' && $record->insuranceConfirmation && ! $record->insuranceConfirmation->isChargeAllowed())
            ->action(function (Embarque $record) {
                app(AllowInsuranceCharge::class)($record);

                Notification::make()->title('Seguro habilitado para cobrança com sucesso.')->success()->send();
            });
    }

    /** valoresCompra, valoresDespesa e valoresDespesasDocumentacao (legado): PDF da relação de despesas. */
    private function statementAction(string $name, string $label, string $kind): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(function (Embarque $record) use ($kind) {
                try {
                    return app(ExpenseStatementPdf::class)($record, $kind);
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                }
            });
    }
}
