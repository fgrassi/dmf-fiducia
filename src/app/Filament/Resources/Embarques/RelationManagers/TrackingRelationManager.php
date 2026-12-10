<?php

namespace App\Filament\Resources\Embarques\RelationManagers;

use App\Actions\Booking\Tracking\DuplicateTracking;
use App\Actions\Booking\Tracking\FillTrackingPhrase;
use App\Actions\Booking\Tracking\RemoveAgentContact;
use App\Actions\Booking\Tracking\SaveTracking;
use App\Actions\Booking\Tracking\TrackingRecipients;
use App\Actions\Booking\Tracking\TrackingText;
use App\Actions\Portal\ConsultPortal;
use App\Actions\Portal\PortalEvents;
use App\Actions\Portal\PortalReferences;
use App\Actions\Portal\PortalTimeline;
use App\Filament\Support\ReportFields;
use App\Models\Embarque;
use App\Models\FraseTransborda;
use App\Models\IntegracaoPortalEvento;
use App\Models\Transborda;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Rastreamento da reserva (booking/listRastreamento do legado): as mensagens de tracking, com a frase pronta, o ETA e o
 * navio de destino; cada mensagem salva ou duplicada sai por e-mail aos contatos da reserva. Fica de fora o "Enviar histórico", o
 * cadastro de contatos extras da reserva. O Portal Integrador (eventos do armador) abre num modal, com a linha do tempo, a consulta e a cópia dos eventos para uma nova mensagem.
 */
class TrackingRelationManager extends RelationManager
{
    protected static string $relationship = 'trackings';

    protected static ?string $title = 'Rastreamento';

    public bool $portalOnlyUnread = true;

    /** @var list<string> eventos marcados no modal do Portal Integrador */
    public array $portalSelected = [];

    /** Texto dos eventos copiados, entregue ao formulário de nova mensagem. */
    public ?string $portalCopy = null;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        /** @var Embarque $booking */
        $booking = $this->getOwnerRecord();

        return $schema
            ->components([
                Select::make('ref_frase_transborda')
                    ->label('Frase')
                    ->options(fn () => $this->phraseOptions())
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn ($state, $set) => $set('descr', $state ? app(FillTrackingPhrase::class)($booking, (string) FraseTransborda::find($state)?->frase) : '')),
                Textarea::make('descr')
                    ->label('Descrição')
                    ->required()
                    ->rows(8),
                DatePicker::make('data_reg')
                    ->label('Data')
                    ->default(today())
                    ->required(),
                DatePicker::make('eta')
                    ->label('ETA')
                    ->default($booking->chegada_prevista),
                ReportFields::ship('navio_id_destino', 'Navio de destino')
                    ->default($booking->navio_id_destino),
                Text::make(fn () => new HtmlString('A mensagem será enviada para: '.$this->recipientsList()))
                    ->visibleOn('create'),
                Select::make('other_bookings')
                    ->label('Aplicar também a outros bookings')
                    ->multiple()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Embarque::query()->where('booking', 'like', "%{$search}%")->whereKeyNot($booking->getKey())->orderByDesc('data_topo')->limit(30)->pluck('booking', 'embarque_id'))
                    ->getOptionLabelsUsing(fn (array $values) => Embarque::query()->whereKey($values)->pluck('booking', 'embarque_id')->all())
                    ->visibleOn('create'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['author', 'phrase']))
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Nenhuma mensagem de rastreamento')
            ->columns([
                TextColumn::make('data_reg')
                    ->label('Data')
                    ->date('d/m/Y'),
                TextColumn::make('descr')
                    ->label('Descrição')
                    ->html()
                    ->formatStateUsing(fn (?string $state) => TrackingText::html((string) $state))
                    ->wrap(),
                TextColumn::make('author.nome')
                    ->label('Usuário'),
            ])
            ->headerActions([
                $this->portalAction(),
                $this->removeAgentContactAction(),
                CreateAction::make()
                    ->label('Adicionar mensagem')
                    ->fillForm(function (): array {
                        $copied = $this->portalCopy;
                        $this->portalCopy = null;

                        return $copied ? ['descr' => $copied] : [];
                    })
                    ->using(fn (array $data) => $this->save($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (Transborda $record) => ! $record->isSystemGenerated())
                    ->mutateRecordDataUsing(fn (array $data) => $data + ['eta' => $this->getOwnerRecord()->chegada_prevista, 'navio_id_destino' => $this->getOwnerRecord()->navio_id_destino])
                    ->using(fn (Transborda $record, array $data) => $this->save($data, $record)),
                Action::make('duplicar')
                    ->label('Duplicar')
                    ->icon('heroicon-o-document-duplicate')
                    ->requiresConfirmation()
                    ->modalHeading('Duplicar esta mensagem?')
                    ->modalDescription('A cópia leva a data de hoje e é enviada por e-mail aos contatos.')
                    ->visible(fn (Transborda $record) => ! $record->isSystemGenerated())
                    ->action(fn (Transborda $record) => $this->warnIfUnsent(app(DuplicateTracking::class)($record, auth()->id()) ? [] : [$record->embarque_id])),
                DeleteAction::make()
                    ->visible(fn (Transborda $record) => ! $record->isSystemGenerated()),
            ]);
    }

    /** Contatos do agente que hoje recebem o rastreamento (id => "nome (e-mail)"). */
    private function agentContacts(): array
    {
        return collect(app(TrackingRecipients::class)($this->getOwnerRecord()))
            ->where('tipo', 'Agente')
            ->mapWithKeys(fn (array $c) => [$c['agente_contato_id'] => "{$c['nome']} ({$c['email']})"])
            ->all();
    }

    private function portalAction(): Action
    {
        return Action::make('portal')
            ->label('Portal Integrador')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->badge(fn () => $this->portalUnread() ?: null)
            ->badgeColor('danger')
            ->visible(fn () => app(PortalReferences::class)->enabled($this->getOwnerRecord()))
            ->modalHeading(fn () => 'Eventos do Portal Integrador — '.$this->getOwnerRecord()->booking)
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar')
            ->modalContent(function () {
                $booking = $this->getOwnerRecord()->load(['portoOrigem', 'portoDestino']);

                return view('filament.embarques.portal-events', [
                    'booking' => $booking,
                    'sent' => (bool) Embarque::whereKey($booking->getKey())->value('integracao_portal_enviado'),
                    'onlyUnread' => $this->portalOnlyUnread,
                    'timeline' => app(PortalTimeline::class)->build(app(PortalEvents::class)->forBooking($booking->getKey()), $booking),
                ]);
            })
            ->extraModalFooterActions([
                Action::make('portalConsultar')
                    ->label(fn () => Embarque::whereKey($this->getOwnerRecord()->getKey())->value('integracao_portal_enviado') ? 'Consultar portal' : 'Integrar no portal')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (): void {
                        try {
                            $result = app(ConsultPortal::class)($this->getOwnerRecord());
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("Consulta concluída. {$result['count']} evento(s) novo(s).")->success()->send();
                    }),
                Action::make('portalMarcarLidos')
                    ->label('Marcar como lidos')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('gray')
                    ->action(function (): void {
                        $updated = app(PortalEvents::class)->markRead($this->getOwnerRecord()->getKey(), $this->portalSelected);
                        $this->portalSelected = [];

                        Notification::make()->title("{$updated} evento(s) marcado(s) como lido(s).")->success()->send();
                    }),
                Action::make('portalCopiar')
                    ->label('Copiar eventos selecionados')
                    ->icon(Heroicon::OutlinedClipboardDocument)
                    ->color('gray')
                    ->modalHeading('Copiar para uma nova mensagem')
                    ->schema([
                        Toggle::make('mark_read')
                            ->label('Marcar os eventos copiados como lidos')
                            ->default(true),
                    ])
                    ->action(function (array $data): void {
                        $events = IntegracaoPortalEvento::where('embarque_id', $this->getOwnerRecord()->getKey())
                            ->whereIn('integracao_portal_evento_id', array_map('intval', $this->portalSelected))
                            ->orderBy('event_datetime')
                            ->orderBy('integracao_portal_evento_id')
                            ->get();

                        if ($events->isEmpty()) {
                            Notification::make()->title('Selecione ao menos um evento.')->warning()->send();

                            return;
                        }

                        $this->portalCopy = $events->pluck('descricao')->filter()->implode("\n\n");

                        if ($data['mark_read']) {
                            app(PortalEvents::class)->markRead($this->getOwnerRecord()->getKey(), $events->modelKeys());
                        }

                        $this->portalSelected = [];
                        $this->replaceMountedAction('create', context: ['table' => true]);
                    }),
            ]);
    }

    private function portalUnread(): int
    {
        $id = $this->getOwnerRecord()->getKey();

        return app(PortalEvents::class)->unreadCounts([$id])[$id] ?? 0;
    }

    private function removeAgentContactAction(): Action
    {
        return Action::make('removerContatoAgente')
            ->label('Remover contato do agente')
            ->icon('heroicon-o-user-minus')
            ->color('gray')
            ->visible(fn () => $this->agentContacts() !== [])
            ->modalHeading('Remover contato do agente')
            ->modalDescription('O contato deixa de receber o rastreamento só desta reserva. O cadastro do agente não muda.')
            ->schema([
                Select::make('contact')
                    ->label('Contato')
                    ->options(fn () => $this->agentContacts())
                    ->required(),
            ])
            ->action(function (array $data): void {
                app(RemoveAgentContact::class)($this->getOwnerRecord(), (int) $data['contact'], auth()->id());

                Notification::make()
                    ->title('Contato removido desta reserva')
                    ->success()
                    ->send();
            });
    }

    private function recipientsList(): string
    {
        $contacts = app(TrackingRecipients::class)($this->getOwnerRecord());

        return $contacts === []
            ? '<em>nenhum contato</em>'
            : '<ul>'.collect($contacts)->map(fn (array $c) => '<li>'.e("{$c['nome']} ({$c['email']}) [{$c['tipo']}]").'</li>')->implode('').'</ul>';
    }

    private function save(array $data, ?Transborda $record = null): Transborda
    {
        $save = app(SaveTracking::class);
        $tracking = $save($this->getOwnerRecord(), $data, auth()->id(), $record);
        $this->warnIfUnsent($save->unsent);

        return $tracking;
    }

    /** @param list<int|string> $unsent */
    private function warnIfUnsent(array $unsent): void
    {
        if ($unsent !== []) {
            Notification::make()
                ->title('Atenção! Um ou mais contatos não possuíam e-mail válido ou o envio falhou.')
                ->warning()
                ->send();
        }
    }

    /**
     * Frases por categoria (sem as categorias do sistema) e, no fim, as sem categoria.
     *
     * @return array<string, array<int, string>>
     */
    private function phraseOptions(): array
    {
        $phrases = FraseTransborda::query()->orderBy('valor')->get()->groupBy('categoria_id');
        $categories = DB::table('frase_categoria')->whereNotIn('id', Transborda::SYSTEM_CATEGORIES)->orderBy('nome')->pluck('nome', 'id');

        return $categories
            ->mapWithKeys(fn (string $name, int $id) => [$name => ($phrases[$id] ?? collect())->pluck('valor', 'id')->all()])
            ->filter()
            ->when($phrases->has(''), fn ($groups) => $groups->put('(sem categoria)', $phrases['']->pluck('valor', 'id')->all()))
            ->all();
    }
}
