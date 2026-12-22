<?php

namespace App\Filament\Resources\Charges\Schemas;

use App\Actions\Cobranca\Boleto\CancelBoleto;
use App\Actions\Cobranca\Boleto\ChangeBoleto;
use App\Actions\Cobranca\Boleto\CheckBoletoStatus;
use App\Actions\Cobranca\Documents\DebitNote;
use App\Actions\Cobranca\Documents\DeclarationPdf;
use App\Actions\Cobranca\Items\DeleteItems;
use App\Actions\Cobranca\Listing\ChargeDueDate;
use App\Actions\Cobranca\Maintenance\EditDueDate;
use App\Actions\Cobranca\Maintenance\EditPartyData;
use App\Actions\Cobranca\Maintenance\EditPaymentDate;
use App\Actions\Cobranca\Maintenance\EditReceivingBank;
use App\Actions\Cobranca\Nfse\IssueNfse;
use App\Actions\Cobranca\Rates\SaveCustomRate;
use App\Actions\Cobranca\Receipts\CalculateReceiptValues;
use App\Actions\Cobranca\Receipts\DeleteReceipts;
use App\Actions\Cobranca\Receipts\SendBoletoReceipt;
use App\Actions\Cobranca\Settlement\BoletoSettlement;
use App\Enums\Cobranca\ChargeStatus;
use App\Models\Escritorio;
use App\Models\FinCharges;
use App\Models\FinChargesBoletoSicredi;
use App\Services\Cobranca\ChargeDetails;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Página da cobrança (showSuccess do legado): coluna esquerda com os dados financeiros, direita com baixa/recibos/NFS-e. */
class ChargeInfolist
{
    /** Adicionar Cotação Negociada (todos os campos obrigatórios, como no legado). */
    private static function addCustomRate(): Action
    {
        return Action::make('adicionarCotacao')
            ->label('Adicionar Cotação Negociada')
            ->icon(Heroicon::PlusCircle)
            ->link()
            ->modalHeading('Adicionar Cotação Negociada')
            ->modalWidth('md')
            ->schema(fn (FinCharges $record) => [
                Select::make('ref_currency')->label('Moeda')->required()
                    ->options(SaveCustomRate::currencyOptions($record)),
                TextInput::make('custom_rate')->label('Valor Negociado')->required()->placeholder('0,0000'),
                Textarea::make('note')->label('Observações')->required(),
            ])
            ->action(function (array $data, FinCharges $record, Action $action) {
                try {
                    app(SaveCustomRate::class)($record, (int) $data['ref_currency'], $data['custom_rate'], $data['note'], auth()->id());
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Cotação negociada cadastrada.')->success()->send();
            });
    }

    /** Excluir despesas (excluirItensIc do legado): cobrança em aberto com mais de um item; nunca todos. */
    private static function deleteItems(): Action
    {
        return Action::make('excluirDespesas')
            ->label('Excluir despesas')
            ->icon(Heroicon::Trash)
            ->color('danger')
            ->link()
            ->visible(fn (FinCharges $record) => $record->status === ChargeStatus::Open && $record->items()->count() > 1)
            ->modalHeading('Excluir despesas da cobrança')
            ->modalDescription(fn (FinCharges $record) => DeleteItems::hasIssuedNfse($record)
                ? 'Atenção: esta IC já possui NFS-e autorizada. Após a exclusão, recalcule a cobrança e atualize a NFS-e com o valor atual (substituição ou cancelamento, conforme permitido para a nota).'
                : null)
            ->modalSubmitActionLabel('Excluir selecionadas')
            ->modalWidth('2xl')
            ->schema(fn (FinCharges $record) => [
                CheckboxList::make('item_ids')
                    ->label('Selecione as despesas que deseja remover desta cobrança')
                    ->options(collect(app(ChargeDetails::class)->items($record))
                        ->mapWithKeys(fn (array $i) => [$i['id'] => "{$i['expense']} ({$i['value']})"]))
                    ->required(),
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->helperText('Obrigatória, mínimo 15 caracteres.')
                    ->required()
                    ->minLength(15)
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (array $data, FinCharges $record, Action $action) {
                try {
                    $message = app(DeleteItems::class)($record, $data['item_ids'], $data['justificativa'], auth()->user());
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()
                    ->title($message)
                    ->status(DeleteItems::hasIssuedNfse($record) ? 'warning' : 'success')
                    ->send();
            });
    }

    /** Edição do vencimento direto na página (x-editable do legado), pré-preenchida com o prazo final. */
    private static function editDueDate(): Action
    {
        return Action::make('editarVencimento')
            ->icon(Heroicon::PencilSquare)
            ->tooltip('Alterar vencimento')
            ->modalHeading('Alterar vencimento')
            ->modalWidth('sm')
            ->fillForm(fn (FinCharges $record) => [
                'due_date' => (app(ChargeDueDate::class)->final($record) ?? $record->due_date)?->toDateString(),
            ])
            ->schema([DatePicker::make('due_date')->label('Data de Vencimento')->required()])
            ->action(function (array $data, FinCharges $record, Action $action) {
                try {
                    app(EditDueDate::class)($record, $data['due_date'], auth()->id());
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Vencimento atualizado.')->success()->send();
            });
    }

    /** Data de pagamento ou vencimento do boleto, editada direto na página (x-editable do legado): gerente ou supervisor. */
    private static function editPaymentDate(string $field, string $label): Action
    {
        return Action::make("editar_{$field}")
            ->icon(Heroicon::PencilSquare)
            ->tooltip("Alterar {$label}")
            ->modalHeading("Alterar {$label}")
            ->modalWidth('sm')
            ->visible(fn (FinCharges $record) => EditPaymentDate::allowed(auth()->user()) && EditPaymentDate::appliesTo($record, $field))
            ->fillForm(fn (FinCharges $record) => [$field => $record->getRawOriginal($field) ? substr($record->getRawOriginal($field), 0, 10) : null])
            ->schema([DatePicker::make($field)->label($label)->required()])
            ->action(function (array $data, FinCharges $record, Action $action) use ($field, $label) {
                try {
                    app(EditPaymentDate::class)($record, $field, $data[$field], auth()->user());
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title("{$label}: data atualizada.")->success()->send();
            });
    }

    /** Linha rótulo/data da baixa, com o lápis de edição para quem pode. */
    private static function settlementDate(string $field, string $label): Grid
    {
        return Grid::make(['default' => 2])
            ->schema([
                TextEntry::make("{$field}_label")
                    ->hiddenLabel()
                    ->state($label)
                    ->weight('bold'),
                TextEntry::make($field)
                    ->hiddenLabel()
                    ->alignEnd()
                    ->placeholder('—')
                    ->state(fn (FinCharges $r) => filled($r->getRawOriginal($field)) && ! str_starts_with($r->getRawOriginal($field), '0000')
                        ? Carbon::parse($r->getRawOriginal($field))->format('d/m/Y')
                        : null)
                    ->suffixAction(self::editPaymentDate($field, $label)),
            ]);
    }

    /** Banco do recebimento da baixa manual, informado direto na página (x-editable select do legado): gerente ou supervisor. */
    private static function editReceivingBank(): Action
    {
        return Action::make('editar_ref_bank')
            ->icon(Heroicon::PencilSquare)
            ->tooltip('Alterar banco do recebimento')
            ->modalHeading('Banco do recebimento')
            ->modalWidth('sm')
            ->visible(fn (FinCharges $record) => EditPaymentDate::allowed(auth()->user()))
            ->fillForm(fn (FinCharges $record) => ['ref_bank' => $record->ref_bank])
            ->schema([
                Select::make('ref_bank')
                    ->label('Banco')
                    ->options(fn () => DB::table('cmn_banks')->orderBy('name')->get()->mapWithKeys(fn ($b) => [$b->id => EditReceivingBank::name($b)]))
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, FinCharges $record, Action $action) {
                try {
                    app(EditReceivingBank::class)($record, (int) $data['ref_bank'], auth()->user());
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Banco do recebimento atualizado.')->success()->send();
            });
    }

    /** Linha Banco da baixa manual: o ícone de aviso sinaliza o que falta para o arquivo de integração contábil. */
    private static function receivingBank(): Grid
    {
        return Grid::make(['default' => 2])
            ->schema([
                TextEntry::make('ref_bank_label')
                    ->hiddenLabel()
                    ->state('Banco')
                    ->weight('bold'),
                TextEntry::make('ref_bank')
                    ->hiddenLabel()
                    ->alignEnd()
                    ->placeholder('—')
                    ->state(fn (FinCharges $r) => $r->ref_bank ? EditReceivingBank::name(DB::table('cmn_banks')->where('id', $r->ref_bank)->first()) : null)
                    ->icon(fn (FinCharges $r) => $r->ref_bank ? null : Heroicon::ExclamationCircle)
                    ->iconColor('danger')
                    ->iconPosition(IconPosition::After)
                    ->tooltip(fn (FinCharges $r) => $r->ref_bank ? null : 'Falta o banco do recebimento')
                    ->suffixAction(self::editReceivingBank()),
            ]);
    }

    /** substituirDeclaracao do legado: regrava o PDF com fundo da declaração mais recente, sem e-mail. */
    private static function regenerateDeclaration(): Action
    {
        return Action::make('substituirDeclaracao')
            ->label('Gerar PDF novamente')
            ->icon(Heroicon::ArrowPath)
            ->link()
            ->visible(fn (FinCharges $record) => $record->boletoPayments()->exists())
            ->requiresConfirmation()
            ->modalHeading('Gerar PDF com fundo')
            ->modalDescription('O PDF salvo (com fundo) será sobrescrito com os dados atuais da cobrança, inclusive a data de vencimento. Nenhum e-mail será enviado. Deseja continuar?')
            ->modalSubmitActionLabel('Sim, gerar PDF')
            ->action(function (FinCharges $record) {
                try {
                    app(BoletoSettlement::class)->regenerateDeclaration($record, (int) $record->boletoPayments()->max('id'), auth()->id());
                } catch (DomainException $e) {
                    Notification::make()->title("Não foi possível gerar o PDF da declaração: {$e->getMessage()}")->danger()->send();

                    return;
                }

                Notification::make()->title('PDF da declaração gerado novamente com os dados atuais. Nenhum e-mail foi enviado.')->success()->send();
            });
    }

    /** Dados do Exportador/Importador editados direto na página (x-editable textarea do legado). */
    private static function editPartyData(string $field, string $label): Action
    {
        return Action::make("editar_{$field}")
            ->icon(Heroicon::PencilSquare)
            ->tooltip("Alterar {$label}")
            ->modalHeading("Alterar {$label}")
            ->modalWidth('md')
            ->fillForm(fn (FinCharges $record) => [$field => $record->{$field}])
            ->schema([Textarea::make($field)->label($label)->rows(5)])
            ->action(function (array $data, FinCharges $record) use ($field, $label) {
                app(EditPartyData::class)($record, $field, $data[$field], auth()->id());
                Notification::make()->title("{$label} atualizado.")->success()->send();
            });
    }

    /** Escritório do agente (editEscritorio do legado): só os escritórios do representante do embarque. */
    private static function editOffice(): Action
    {
        return Action::make('editarEscritorio')
            ->icon(Heroicon::PencilSquare)
            ->tooltip('Alterar escritório')
            ->modalHeading('Alterar escritório')
            ->modalWidth('sm')
            ->fillForm(fn (FinCharges $record) => ['escritorio_id' => $record->escritorio_id])
            ->schema(fn (FinCharges $record) => [
                Select::make('escritorio_id')
                    ->label('Escritório')
                    ->placeholder('Não Definido')
                    ->options(Escritorio::query()
                        ->where('pessoa_id', $record->embarque->pessoa_id_representante)
                        ->orderBy('nome')
                        ->pluck('nome', 'escritorio_id')),
            ])
            ->action(function (array $data, FinCharges $record) {
                $record->forceFill(['escritorio_id' => $data['escritorio_id']])->save();
                Notification::make()->title('Escritório atualizado.')->success()->send();
            });
    }

    /** Adicionar Escritório (addEscritorioBaixa do legado): cadastra no representante do embarque. */
    private static function addOffice(): Action
    {
        return Action::make('adicionarEscritorio')
            ->label('Adicionar Escritório')
            ->icon(Heroicon::PlusCircle)
            ->link()
            ->modalHeading('Adicionar Escritório')
            ->modalWidth('md')
            ->schema([
                TextInput::make('nome')->label('Nome')->required()->maxLength(255),
                TextInput::make('nif')->label('NIF')->required()->maxLength(255),
                Textarea::make('observacoes')->label('Observações')->rows(5),
            ])
            ->action(function (array $data, FinCharges $record) {
                Escritorio::forceCreate([...$data, 'pessoa_id' => $record->embarque->pessoa_id_representante]);
                Notification::make()->title('Escritório cadastrado.')->success()->send();
            });
    }

    /** deleteRecibo do legado: remove a baixa (recibos, declarações e arquivos de NF) e a cobrança volta para "em aberto". */
    public static function deleteReceipts(): Action
    {
        return Action::make('removerRecibo')
            ->label('Remover baixa')
            ->icon(Heroicon::Trash)
            ->color('danger')
            ->link()
            ->visible(fn (FinCharges $record) => DeleteReceipts::allowed($record, auth()->user()))
            ->modalHeading('Remover baixa')
            ->modalDescription('A baixa será removida e a cobrança voltará para "em aberto". Informe a justificativa.')
            ->modalSubmitActionLabel('Sim, remover')
            ->schema(fn (FinCharges $record) => [
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->placeholder('Informe o motivo da remoção da baixa')
                    ->required()
                    ->maxLength(1000)
                    ->rows(3),
                ...(DeleteReceipts::hasFiles($record) ? [
                    Checkbox::make('confirma_arquivos')
                        ->label('Confirmo que recibos, declarações, recibos de boleto e arquivos de NF serão excluídos')
                        ->accepted()
                        ->validationMessages(['accepted' => 'Confirme que os arquivos e documentos serão excluídos.']),
                ] : []),
                ...(DeleteItems::hasIssuedNfse($record) ? [
                    Checkbox::make('confirma_nfse')
                        ->label('Confirmo que a NFS-e autorizada permanece')
                        ->accepted()
                        ->validationMessages(['accepted' => 'Confirme que a NFS-e autorizada permanece.']),
                ] : []),
            ])
            ->action(function (array $data, FinCharges $record, Action $action) {
                try {
                    app(DeleteReceipts::class)(
                        $record,
                        auth()->user(),
                        $data['justificativa'],
                        (bool) ($data['confirma_arquivos'] ?? false),
                        (bool) ($data['confirma_nfse'] ?? false),
                    );
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Baixa removida. A cobrança voltou para em aberto.')->success()->send();
            });
    }

    /** calcularValorRecibos do legado: regrava o valor de todos os recibos (um por grupo de NFS-e). */
    private static function calculateReceipts(): Action
    {
        return Action::make('calcularRecibos')
            ->label('Calcular')
            ->icon(Heroicon::Calculator)
            ->link()
            ->visible(fn (FinCharges $record) => $record->receipts()->exists())
            ->requiresConfirmation()
            ->modalHeading('Calcular recibos')
            ->modalDescription('Recalcular e gravar o total de todos os recibos desta cobrança?')
            ->modalSubmitActionLabel('Sim, calcular')
            ->action(function (FinCharges $record, Action $action) {
                try {
                    app(CalculateReceiptValues::class)($record);
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Valores dos recibos recalculados.')->success()->send();
            });
    }

    /** "Enviar declaração" do legado: chama enviaReciboBoleto, que gera e envia um novo Recibo do Boleto. */
    private static function sendDeclaration(): Action
    {
        return Action::make('enviarDeclaracao')
            ->label('Enviar declaração')
            ->icon(Heroicon::Envelope)
            ->link()
            ->visible(fn (FinCharges $record) => $record->boletoPayments()->exists())
            ->requiresConfirmation()
            ->modalHeading('Enviar declaração')
            ->modalDescription('Tem certeza que deseja enviar o recibo?')
            ->modalSubmitActionLabel('Sim, enviar')
            ->action(function (FinCharges $record) {
                app(SendBoletoReceipt::class)($record);
                Notification::make()->title('Recibo do boleto gerado e enviado.')->success()->send();
            });
    }

    /** Imprimir a justificativa da baixa manual (imprimirDiv do legado). */
    private static function printJustification(): Action
    {
        return Action::make('imprimirJustificativa')
            ->label('Imprimir')
            ->icon(Heroicon::Printer)
            ->link()
            ->alpineClickHandler(<<<'JS'
                const w = window.open('', '', 'height=600,width=800');
                w.document.title = 'Impressão';
                w.document.body.innerHTML = document.getElementById('justificativa').innerHTML;
                w.print();
                JS);
    }

    /** Quadro "Boleto Sicredi": um bloco por boleto da cobrança (um por parcela do cliente), cada um com o PDF, a consulta do status e o pedido de baixa. */
    private static function boletoSection(): Section
    {
        return Section::make('Boleto Sicredi')
            ->key('boleto_sicredi')
            ->visible(fn (FinCharges $r) => self::boletos($r)->contains(fn (FinChargesBoletoSicredi $b) => $b->status === 'erro' || $b->isIssued() || filled($b->nosso_numero)))
            ->schema(fn (FinCharges $record) => self::boletos($record)->map(fn (FinChargesBoletoSicredi $boleto) => self::boletoBlock($boleto))->all());
    }

    /** @return Collection<int, FinChargesBoletoSicredi> */
    private static function boletos(FinCharges $charge): Collection
    {
        return once(fn () => FinChargesBoletoSicredi::listFor($charge->getKey()));
    }

    private static function boletoBlock(FinChargesBoletoSicredi $boleto): Section
    {
        $run = function (Action $action, callable $call): string {
            try {
                return (string) $call();
            } catch (DomainException $e) {
                Notification::make()->title($e->getMessage())->danger()->send();
                $action->halt();
            }
        };
        $entry = fn (string $name, string $label, mixed $value) => TextEntry::make("boleto_{$boleto->id}_{$name}")->label($label)->state($value);

        return Section::make($boleto->parcela_indice ? "Boleto {$boleto->parcela_indice}" : 'Boleto')
            ->key("boleto_{$boleto->id}")
            ->compact()
            ->columns(2)
            ->headerActions([
                Action::make("abrirBoleto_{$boleto->id}")
                    ->label('Abrir PDF')
                    ->icon(Heroicon::DocumentText)
                    ->link()
                    ->visible((bool) $boleto->pdfPath())
                    ->action(fn () => Storage::disk('tracking_uploads')->download($boleto->pdfPath())),
                Action::make("consultarBoleto_{$boleto->id}")
                    ->label('Consultar status')
                    ->icon(Heroicon::ArrowPath)
                    ->link()
                    ->visible(filled($boleto->nosso_numero))
                    ->action(function (Action $action) use ($boleto, $run) {
                        $situation = $run($action, fn () => app(CheckBoletoStatus::class)($boleto->fresh(), auth()->id()));
                        Notification::make()->title("Situação Sicredi: {$situation}")->success()->send();
                    }),
                Action::make("alterarBoleto_{$boleto->id}")
                    ->label('Alterar')
                    ->icon(Heroicon::Pencil)
                    ->link()
                    ->visible(fn (FinCharges $record) => $boleto->isIssued() && $record->status === ChargeStatus::Open)
                    ->modalHeading('Alterar boleto Sicredi')
                    ->modalDescription('O vencimento e o desconto são alterados no próprio título. Se o valor mudar, o boleto atual é baixado e um novo é gerado.')
                    ->modalWidth('md')
                    ->fillForm(fn () => [
                        'data_vencimento' => $boleto->data_vencimento?->toDateString(),
                        'valor' => $boleto->valor,
                        'desconto' => $boleto->desconto_valor,
                        'data_desconto' => $boleto->desconto_data?->toDateString(),
                    ])
                    ->schema([
                        DatePicker::make('data_vencimento')
                            ->label('Vencimento')
                            ->required()
                            ->minDate(today()->addDay()),
                        TextInput::make('valor')
                            ->label('Valor')
                            ->prefix('R$')
                            ->numeric()
                            ->required(),
                        TextInput::make('desconto')
                            ->label('Desconto')
                            ->prefix('R$')
                            ->numeric()
                            ->live(onBlur: true),
                        DatePicker::make('data_desconto')
                            ->label('Desconto válido até')
                            ->required(fn (Get $get) => (float) $get('desconto') > 0),
                    ])
                    ->action(function (array $data, Action $action) use ($boleto, $run) {
                        $result = null;
                        $run($action, function () use ($boleto, $data, &$result) {
                            $result = app(ChangeBoleto::class)($boleto->fresh(), $data, auth()->id());

                            return '';
                        });
                        Notification::make()->title($result['message'])->status($result['warning'] ? 'warning' : 'success')->send();
                    }),
                Action::make("pedirBaixaBoleto_{$boleto->id}")
                    ->label('Baixar boleto')
                    ->icon(Heroicon::XCircle)
                    ->color('danger')
                    ->link()
                    ->visible($boleto->isIssued())
                    ->requiresConfirmation()
                    ->modalHeading('Baixar boleto Sicredi')
                    ->modalDescription('Enviar pedido de baixa deste boleto à Sicredi? A cobrança não será alterada.')
                    ->modalSubmitActionLabel('Sim, baixar')
                    ->action(function (Action $action) use ($boleto, $run) {
                        $run($action, fn () => app(CancelBoleto::class)($boleto->fresh(), auth()->id()));
                        Notification::make()->title('Pedido de baixa enviado à Sicredi.')->success()->send();
                    }),
            ])
            ->schema([
                $entry('status', 'Status', $boleto->status),
                $entry('vencimento', 'Vencimento', $boleto->data_vencimento?->format('d/m/Y')),
                $entry('valor', 'Valor', 'R$ '.number_format($boleto->valor, 2, ',', '.')),
                $entry('nosso_numero', 'Nosso número', $boleto->nosso_numero)->placeholder('—'),
                $entry('desconto', 'Desconto', $boleto->desconto_valor > 0
                    ? 'R$ '.number_format($boleto->desconto_valor, 2, ',', '.').($boleto->desconto_data ? ' até '.$boleto->desconto_data->format('d/m/Y') : '')
                    : null)->visible($boleto->desconto_valor > 0),
                $entry('liquidacao', 'Liquidação', $boleto->data_liquidacao
                    ? 'R$ '.number_format((float) $boleto->valor_liquidacao, 2, ',', '.').' em '.$boleto->data_liquidacao->format('d/m/Y')
                    : null)->visible((bool) $boleto->data_liquidacao),
                $entry('linha', 'Linha digitável', $boleto->linha_digitavel)->copyable()->placeholder('—')->columnSpanFull(),
                $entry('erro', 'Erro', $boleto->erro_mensagem)->color('danger')->columnSpanFull()->visible(filled($boleto->erro_mensagem)),
            ]);
    }

    public static function configure(Schema $schema): Schema
    {
        $details = fn () => app(ChargeDetails::class);
        $brl = fn (mixed $value) => 'R$ '.number_format((float) $value, 2, ',', '.');
        // url do próprio item num RepeatableEntry (state de cada linha é um array com 'url')
        $itemUrl = fn (TextEntry $component) => $component->getContainer()->getConstantState()['url'] ?? null;
        $rows = fn (string $name, callable $source) => RepeatableEntry::make($name)
            ->hiddenLabel()
            ->contained(false)
            ->columns(2)
            ->state(fn (FinCharges $r) => $source($r))
            ->schema([
                TextEntry::make('label')
                    ->hiddenLabel()
                    ->weight('bold'),
                TextEntry::make('value')
                    ->hiddenLabel()
                    ->placeholder('—')
                    ->alignEnd()
                    ->url($itemUrl)
                    ->openUrlInNewTab(),
            ]);
        // linha rótulo/valor no mesmo formato de $rows, com ação de edição no valor
        $editable = fn (string $label, TextEntry $value) => Grid::make(['default' => 2])
            ->schema([
                TextEntry::make("{$value->getName()}_label")
                    ->hiddenLabel()
                    ->state($label)
                    ->weight('bold'),
                $value
                    ->hiddenLabel()
                    ->alignEnd(),
            ]);
        $booking = fn (FinCharges $r) => once(fn () => $details()->booking($r));
        $hasAgent = fn (FinCharges $r) => (bool) $r->embarque->pessoa_id_representante;
        $status = fn (int ...$in) => fn (FinCharges $r) => in_array($r->status->value, $in, true);

        return $schema
            ->components([
                Grid::make(2)
                    ->columnSpanFull()
                    ->schema([
                        Group::make([
                            Section::make('Informações Financeiras')
                                ->schema([
                                    TextEntry::make('status')
                                        ->label('Status')
                                        ->badge()
                                        ->formatStateUsing(fn (ChargeStatus $state) => $state->label())
                                        ->color(fn (ChargeStatus $state) => $state->isSettled() ? 'success' : 'gray'),
                                    TextEntry::make('type.name')
                                        ->label('Tipo'),
                                    Grid::make(['default' => 2])
                                        ->schema([
                                            TextEntry::make('created_at')
                                                ->label('Data (Cobrança)')
                                                ->date('d/m/Y'),
                                            TextEntry::make('vencimento')
                                                ->label('Data de Vencimento')
                                                ->state(fn (FinCharges $r) => app(ChargeDueDate::class)->display($r))
                                                ->formatStateUsing(fn ($state) => $state instanceof CarbonInterface
                                                    ? $state->format('d/m/Y')
                                                    : $state)
                                                ->suffixAction(self::editDueDate()),
                                        ]),
                                    $rows('booking_head', fn (FinCharges $r) => $booking($r)['head']),
                                    $editable('Dados do Exportador', TextEntry::make('nome_exportador')
                                        ->default('—')
                                        ->html()
                                        ->formatStateUsing(fn ($state) => nl2br(e((string) $state)))
                                        ->suffixAction(self::editPartyData('nome_exportador', 'Dados do Exportador'))),
                                    $rows('booking_importer', fn (FinCharges $r) => $booking($r)['importer']),
                                    $editable('Dados do Importador', TextEntry::make('nome_importador')
                                        ->default('—')
                                        ->html()
                                        ->formatStateUsing(fn ($state) => nl2br(e((string) $state)))
                                        ->suffixAction(self::editPartyData('nome_importador', 'Dados do Importador'))),
                                    $rows('booking_agent', fn (FinCharges $r) => $booking($r)['agent']),
                                    $editable('Escritório', TextEntry::make('escritorio.nome')
                                        ->default('Não Definido')
                                        ->suffixAction(self::editOffice()))
                                        ->visible($hasAgent),
                                    Actions::make([self::addOffice()])
                                        ->key('escritorio_actions')
                                        ->visible($hasAgent),
                                    $rows('booking_tail', fn (FinCharges $r) => $booking($r)['tail']),
                                ]),
                            Section::make('Containers')
                                ->schema([
                                    ViewEntry::make('containers')
                                        ->hiddenLabel()
                                        ->view('filament.charges.containers-table')
                                        ->state(fn (FinCharges $r) => $details()->containers($r)),
                                ]),
                            Section::make('Cotações Negociadas')
                                ->key('cotacoes')
                                ->headerActions([self::addCustomRate()])
                                ->schema([
                                    ViewEntry::make('negotiated_rates')
                                        ->hiddenLabel()
                                        ->view('filament.charges.custom-rates-table')
                                        ->state(fn (FinCharges $r) => $details()->customRates($r)),
                                ]),
                            Section::make('Itens da Cobrança')
                                ->key('itens')
                                ->headerActions([self::deleteItems()])
                                ->schema([
                                    ViewEntry::make('items_table')
                                        ->hiddenLabel()
                                        ->view('filament.charges.items-table')
                                        ->state(fn (FinCharges $r) => [
                                            'items' => $details()->items($r),
                                            'discount' => (float) $r->discount > 0 && $r->discount_status ? $brl($r->discount) : null,
                                            'iof' => $brl($r->valor_iof),
                                            'iof_manual' => (bool) $r->ctr_valor_iof,
                                            // legado: total gravado menos o desconto
                                            'total' => $brl((float) $r->total_value - (float) $r->discount),
                                        ]),
                                ]),
                            Section::make('Contatos da Cobrança')
                                ->schema([
                                    ViewEntry::make('contacts')
                                        ->hiddenLabel()
                                        ->view('filament.charges.contacts-table')
                                        ->state(fn (FinCharges $r) => $details()->contacts($r)),
                                ]),
                            Section::make('Histórico da IC')
                                ->schema([
                                    ViewEntry::make('history_table')
                                        ->hiddenLabel()
                                        ->view('filament.charges.history-table')
                                        ->state(fn (FinCharges $r) => $details()->history($r)),
                                ]),
                        ]),
                        Group::make([
                            self::boletoSection(),
                            Section::make('Baixa Bancária')
                                ->visible($status(1))
                                ->schema([
                                    $rows('bank_head', fn (FinCharges $r) => $details()->bankSettlementHead($r)),
                                    self::settlementDate('payment_date', 'Data de Pagamento'),
                                    $rows('bank', fn (FinCharges $r) => $details()->bankSettlement($r)),
                                ]),
                            Section::make('Recibos')
                                ->key('recibos')
                                ->visible($status(1))
                                ->headerActions([
                                    self::calculateReceipts(),
                                    self::deleteReceipts(),
                                ])
                                ->schema([
                                    ViewEntry::make('receipts')
                                        ->hiddenLabel()
                                        ->view('filament.charges.receipts-table')
                                        ->state(fn (FinCharges $r) => $details()->receipts($r)),
                                ]),
                            Section::make('Baixa Por Boleto')
                                ->visible($status(2))
                                ->schema([
                                    self::settlementDate('payment_confirmation', 'Vencimento do boleto'),
                                    self::settlementDate('payment_date', 'Data de Pagamento'),
                                    $rows('boleto', fn (FinCharges $r) => $details()->boletoSettlement($r)),
                                ]),
                            Section::make('Declarações')
                                ->key('declaracoes')
                                ->visible($status(2))
                                ->headerActions([
                                    self::regenerateDeclaration(),
                                    self::sendDeclaration(),
                                    // xlsRecibo?bid= do legado: a declaração mais recente
                                    Action::make('declaracaoSemFundo')
                                        ->label('PDF sem fundo')
                                        ->icon(Heroicon::DocumentText)
                                        ->link()
                                        ->visible(fn (FinCharges $record) => $record->boletoPayments()->exists())
                                        ->action(fn (FinCharges $record) => app(DeclarationPdf::class)($record)),
                                    Action::make('notaDebitoDeclaracao')
                                        ->label('Nota de Débito')
                                        ->icon(Heroicon::TableCells)
                                        ->link()
                                        ->visible(fn (FinCharges $record) => $record->boletoPayments()->exists())
                                        ->action(fn (FinCharges $record) => app(DebitNote::class)($record, $record->boletoPayments()->max('id'))),
                                    self::deleteReceipts(),
                                ])
                                ->schema([
                                    RepeatableEntry::make('declarations')
                                        ->hiddenLabel()
                                        ->columns(2)
                                        ->placeholder('Nenhuma declaração.')
                                        ->state(fn (FinCharges $r) => $details()->declarations($r))
                                        ->schema([
                                            TextEntry::make('file')
                                                ->label('Arquivo')
                                                ->placeholder('—')
                                                ->url($itemUrl)
                                                ->openUrlInNewTab(),
                                            TextEntry::make('due')
                                                ->label('Vencimento')
                                                ->placeholder('—'),
                                        ]),
                                ]),
                            Section::make('Baixa Manual')
                                ->key('baixa_manual')
                                ->visible($status(3))
                                ->headerActions([self::printJustification()])
                                ->schema([
                                    self::settlementDate('payment_date', 'Data de pagamento'),
                                    TextEntry::make('payment_date_hint')
                                        ->hiddenLabel()
                                        ->state(fn (FinCharges $r) => 'Sem data de pagamento, a integração usa o vencimento '.Carbon::parse($r->getRawOriginal('due_date'))->format('d/m/Y').'.')
                                        ->visible(fn (FinCharges $r) => (blank($r->getRawOriginal('payment_date')) || str_starts_with($r->getRawOriginal('payment_date'), '0000'))
                                            && filled($r->getRawOriginal('due_date')) && ! str_starts_with($r->getRawOriginal('due_date'), '0000')),
                                    self::receivingBank(),
                                    TextEntry::make('obs')
                                        ->label('Justificativa')
                                        ->extraAttributes(['id' => 'justificativa'])
                                        ->placeholder('—')
                                        ->html()
                                        ->formatStateUsing(fn ($state) => nl2br(e((string) $state))),
                                ]),
                            Section::make('Recibo do Boleto')
                                ->visible(fn (FinCharges $r) => count($details()->boletoReceipts($r)) > 0)
                                ->schema([
                                    RepeatableEntry::make('boleto_receipts')
                                        ->hiddenLabel()
                                        ->state(fn (FinCharges $r) => $details()->boletoReceipts($r))
                                        ->schema([
                                            TextEntry::make('file')
                                                ->hiddenLabel()
                                                ->url($itemUrl)
                                                ->openUrlInNewTab(),
                                        ]),
                                ]),
                            Section::make('NFSe')
                                ->visible(fn (FinCharges $r) => $r->nfses()->exists() || $r->status->isSettled() || app(IssueNfse::class)->canGenerate($r))
                                ->headerActions([
                                    Action::make('abrirGerarNfse')
                                        ->label('Gerar NFSe')
                                        ->icon(Heroicon::DocumentPlus)
                                        ->color('gray')
                                        ->visible(fn (FinCharges $record) => app(IssueNfse::class)->canGenerate($record))
                                        ->alpineClickHandler("\$wire.mountAction('gerarNfse')"),
                                ])
                                ->schema([
                                    ViewEntry::make('nfse_rows')
                                        ->hiddenLabel()
                                        ->view('filament.charges.nfse-table')
                                        ->state(fn (FinCharges $r) => $details()->nfses($r)),
                                ]),
                            Section::make('Documentos enviados')
                                ->visible($status(0, 2, 3, 1))
                                ->schema([
                                    RepeatableEntry::make('documents')
                                        ->hiddenLabel()
                                        ->columns(2)
                                        ->placeholder('Nenhum documento enviado.')
                                        ->state(fn (FinCharges $r) => $details()->sentDocuments($r))
                                        ->schema([
                                            TextEntry::make('file')
                                                ->label('Arquivo')
                                                ->url($itemUrl)
                                                ->openUrlInNewTab(),
                                            TextEntry::make('date')
                                                ->label('Data')
                                                ->placeholder('—'),
                                        ]),
                                ]),
                        ]),
                    ]),
            ]);
    }
}
