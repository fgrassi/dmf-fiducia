<?php

namespace App\Actions\Cobranca\Recalculation;

use App\Actions\Cobranca\Boleto\CancelBoleto;
use App\Actions\Cobranca\Boleto\IssueBoleto;
use App\Actions\Cobranca\Boleto\UpdateBoletosAfterRecalculation;
use App\Actions\Cobranca\Items\ChargeIof;
use App\Actions\Cobranca\Items\DeleteItems;
use App\Actions\Cobranca\Items\ItemPricing;
use App\Actions\Cobranca\Maintenance\EditPaymentDate;
use App\Actions\Cobranca\Receipts\DeleteReceipts;
use App\Enums\Cobranca\ChargeStatus;
use App\Models\CmnFile;
use App\Models\FinCharges;
use App\Models\FinChargesBoletoSicredi;
use App\Models\FinChargesLog;
use App\Models\FinChargesNfse;
use App\Models\User;
use App\Services\Cobranca\ChargeDetails;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * recalculaCobranca (legado): recalcula valor unitário, cotação e valor de cada item, IOF e total.
 * A IC baixada também recalcula, só o gerente ou supervisor financeiro e o admin, só esta IC e com justificativa: a baixa é
 * removida antes (recibos, declarações e arquivos de NF apagados, dados da baixa zerados) e o boleto Sicredi é reemitido.
 * Modos: só esta IC, todas as ICs abertas da reserva (todos=s) ou unindo as abertas do mesmo BL na mais antiga (unir=s).
 * Depois do commit, cada IC recalculada passa pelo AfterRecalculation (substituição da NFS-e, PDF e e-mail da IC).
 *
 * @phpstan-type NfseOptions array{reason?:string, justification?:string, emails?:?list<string>}
 */
class RecalculateCharge
{
    public const SINGLE = 'single';

    public const ALL = 'all';

    public const MERGE = 'merge';

    /** Log extra do recálculo com NFS-e autorizada (motivo/justificativa da substituição e e-mails escolhidos). */
    private string $logExtra = '';

    /** @var list<string> resultado da atualização dos boletos Sicredi, para o aviso da tela */
    private array $boletoMessages = [];

    private bool $boletoFailed = false;

    /** Boletos das ICs unidas baixados: a IC que sobra precisa de um novo. */
    private bool $boletosCancelledOnMerge = false;

    /** Justificativa do recálculo da IC baixada (vai para o histórico e o rastreamento). */
    private string $justification = '';

    /** Status que a IC baixada tinha antes de ser reaberta para o recálculo. */
    private ?int $reopenedFrom = null;

    public function __construct(
        private ChargeRates $rates,
        private ChargeIof $iof,
        private ChargeDetails $factors,
        private AfterRecalculation $after,
        private ItemPricing $pricing,
        private UpdateBoletosAfterRecalculation $boletos,
        private CancelBoleto $cancelBoleto,
        private IssueBoleto $issueBoleto,
        private DeleteReceipts $deleteReceipts,
    ) {}

    /** publicarFlashBoletoRecalculo: o resultado da atualização dos boletos da última chamada, se pedida. @return ?array{failed:bool, message:string} */
    public function boletoNotice(): ?array
    {
        return $this->boletoMessages === [] ? null : ['failed' => $this->boletoFailed, 'message' => implode(' ', $this->boletoMessages)];
    }

    /** recalculoBloqueadoPorEdicaoLiberada: o Financeiro liberou a venda de uma despesa da IC e o Comercial ainda não salvou o ajuste. @param list<int> $chargeIds */
    public static function hasReleasedExpenses(array $chargeIds): bool
    {
        return DB::table('fin_charges_items as i')->join('fin_expenses_values as e', 'e.id', '=', 'i.ref_expense')
            ->whereIn('i.ref_charge', $chargeIds)->where('e.edicao_liberada', 1)->exists();
    }

    /** Botão "Todas" só aparece com mais de uma IC na reserva. */
    public static function bookingHasOtherCharges(FinCharges $charge): bool
    {
        return FinCharges::where('ref_booking', $charge->ref_booking)->count() > 1;
    }

    /**
     * @param  bool  $keepIof  "Manter IOF atual ao recalcular" (só no modo SINGLE)
     * @param  NfseOptions  $nfse  motivo da substituição e e-mails do cliente (modal do recálculo com NFS-e autorizada)
     * @param  ?array{due:?string}  $boleto  atualizar_boleto: ajusta os boletos Sicredi emitidos ao valor recalculado, no vencimento
     *                                       informado; ao unir, baixa os boletos das ICs apagadas e emite o da que sobra
     * @param  string  $justification  obrigatória na IC baixada
     * @return FinCharges a IC para onde a tela deve ir (no MERGE, a mais antiga)
     */
    public function __invoke(FinCharges $charge, string $mode, bool $withoutIof, bool $keepIof, User $user, array $nfse = [], ?array $boleto = null, string $justification = ''): FinCharges
    {
        [$this->boletoMessages, $this->boletoFailed, $this->boletosCancelledOnMerge] = [[], false, false];
        [$this->justification, $this->reopenedFrom] = [trim($justification), null];

        $settled = $charge->status !== ChargeStatus::Open;

        if ($settled) {
            $this->ensureCanRecalculateSettled($charge, $mode, $user, $boleto);
        }

        $charges = $this->involved($charge, $mode);

        if ($charges->contains(fn (FinCharges $c) => DeleteItems::hasNfseInProgress($c))) {
            throw new DomainException('Não é possível recalcular enquanto houver NFS-e em processamento. Aguarde a finalização e tente novamente.');
        }

        if (self::hasReleasedExpenses($charges->modelKeys())) {
            throw new DomainException('Não é possível recalcular enquanto houver despesa com edição liberada. Aguarde o Comercial salvar o ajuste.');
        }

        // a IC cujo boleto não pôde ser baixado não é apagada na união
        if ($boleto !== null && $mode === self::MERGE) {
            $charges = $charges->filter(fn (FinCharges $c) => $c->is($charges->first()) || $this->cancelBoletos($c, $user))->values();
        }

        $reason = FinChargesNfse::substitutionReason($nfse['reason'] ?? '');
        $justification = trim((string) ($nfse['justification'] ?? ''));
        $this->logExtra = $reason !== ''
            ? 'Motivo subst. NFS-e: '.FinChargesNfse::SUBSTITUTION_REASONS[$reason].($justification !== '' ? "; justificativa: {$justification}" : '')
            : '';

        // aplicarEmailsDestinoNasCobrancasRelacionadas: a seleção vale para todas as ICs do recálculo
        if (array_key_exists('emails', $nfse) && $nfse['emails'] !== null) {
            $charges->each(function (FinCharges $c) use ($nfse) {
                $c->selectRecipients($nfse['emails']);
                $c->save();
            });
            $this->logExtra = trim($this->logExtra.FinCharges::recipientsLogSummary($nfse['emails']));
        }

        $done = [];
        $files = [];
        $target = DB::transaction(function () use ($charge, $charges, $mode, $withoutIof, $keepIof, $user, $settled, &$done, &$files) {
            if ($settled) {
                $files = $this->reopen($charge, $user);
            }

            if ($mode === self::MERGE) {
                $charge = $this->merge($charges);

                return $done[] = $this->recalculate($charge, $withoutIof, false, $user, $this->factors->allowsRecalculation($charge), true);
            }

            if ($mode === self::ALL) {
                $negotiated = $charge->customRates()->get();

                foreach ($charges as $c) {
                    if ($c->isNot($charge)) {
                        $negotiated->each(fn ($rate) => $rate->replicate()->forceFill(['ref_charge' => $c->id, 'created_at' => $rate->getRawOriginal('created_at')])->save());
                    }

                    // legado: no "Todas" recalcula sempre, e IC com cotação desatualizada é pulada sem erro (sem PDF, e-mail nem NFS-e)
                    if ($recalculated = $this->recalculate($c, $withoutIof, false, $user, true, false, failOnRates: false)) {
                        $done[] = $recalculated;
                    }
                }

                return $charge;
            }

            return $done[] = $this->recalculate($charge, $withoutIof, $keepIof, $user, $this->factors->allowsRecalculation($charge), false);
        });

        // depois do commit, como o legado: PDF, e-mail e NFS-e não voltam atrás
        DeleteReceipts::deleteFiles($files);

        foreach ($done as $c) {
            if ($boleto !== null) {
                $this->updateBoletos($c->refresh(), $user, $boleto['due'] ?? null);
            }

            ($this->after)($c->refresh(), $user->getKey(), $reason ?: '99', $justification);
        }

        return $target;
    }

    /**
     * validarConfirmacoesRecalculo (legado) da IC baixada. As confirmações ("nova baixa", boleto reemitido, notas substituídas)
     * são da tela; aqui ficam o perfil, o modo, a justificativa e o vencimento do boleto novo.
     *
     * @param  ?array{due:?string}  $boleto
     *
     * @throws DomainException
     */
    private function ensureCanRecalculateSettled(FinCharges $charge, string $mode, User $user, ?array $boleto): void
    {
        if (! EditPaymentDate::allowed($user)) {
            throw new DomainException('Somente gerente financeiro, supervisor financeiro ou admin podem recalcular cobrança baixada.');
        }

        if ($mode !== self::SINGLE) {
            throw new DomainException('Cobrança baixada só pode ser recalculada individualmente.');
        }

        if ($this->justification === '') {
            throw new DomainException('Informe a justificativa para recalcular a cobrança baixada.');
        }

        if (! FinChargesBoletoSicredi::hasIssuedOrSettled($charge->id)) {
            return;
        }

        if ($boleto === null) {
            throw new DomainException('Informe o vencimento para reemitir o boleto.');
        }

        if (blank($boleto['due'] ?? null) || $boleto['due'] <= today()->toDateString()) {
            throw new DomainException('A data de vencimento do boleto deve ser posterior ao dia atual.');
        }
    }

    /**
     * reabrirCobrancaParaRecalculo: remove a baixa e registra no histórico.
     *
     * @return list<string> arquivos de NF a apagar do disco depois do commit
     */
    private function reopen(FinCharges $charge, User $user): array
    {
        [$this->reopenedFrom, $files] = $this->deleteReceipts->reopen($charge);

        FinChargesLog::forceCreate([
            'ref_charge' => $charge->id,
            'acao' => 'remocao_baixa',
            'historico' => "Baixa removida para recálculo. Justificativa: {$this->justification}",
            'status_anterior' => $this->reopenedFrom,
            'status_novo' => ChargeStatus::Open->value,
            'created_at' => now(),
            'created_by' => $user->getKey(),
        ]);

        return $files;
    }

    /** baixarBoletosEmitidosDaCobranca: false se algum pedido de baixa falhar (a IC não deve ser apagada). */
    private function cancelBoletos(FinCharges $charge, User $user): bool
    {
        $ok = true;

        foreach (FinChargesBoletoSicredi::allIssued($charge->id) as $boleto) {
            try {
                ($this->cancelBoleto)($boleto, $user->getKey());
                $this->boletosCancelledOnMerge = true;
            } catch (DomainException $e) {
                [$ok, $this->boletoFailed] = [false, true];
                $this->boletoMessages[] = "Não foi possível baixar o boleto da cobrança {$charge->id}: {$e->getMessage()}";
            }
        }

        return $ok;
    }

    /** atualizarBoletoAposRecalculoSeSolicitado: um recálculo cujo boleto não atualizou segue valendo (o aviso diz o que faltou). */
    private function updateBoletos(FinCharges $charge, User $user, ?string $due): void
    {
        if (filled($due) && $due <= today()->toDateString()) {
            [$this->boletoFailed, $this->boletoMessages[]] = [true, 'Boleto não atualizado. A data de vencimento deve ser posterior ao dia atual.'];

            return;
        }

        $result = ($this->boletos)($charge, $user->getKey(), $due);

        if ($result['skipped'] && $this->boletosCancelledOnMerge) {
            $this->boletosCancelledOnMerge = false;

            try {
                $issued = ($this->issueBoleto)->all($charge, $user->getKey(), $due);
                $this->boletoFailed = $this->boletoFailed || ! $issued['ok'];
                $this->boletoMessages[] = $issued['ok'] ? 'Boleto gerado com o valor recalculado.' : "Os boletos das cobranças unidas foram baixados, mas o novo não foi gerado. {$issued['message']}";
            } catch (DomainException $e) {
                [$this->boletoFailed, $this->boletoMessages[]] = [true, "Os boletos das cobranças unidas foram baixados, mas o novo não foi gerado: {$e->getMessage()}"];
            }

            return;
        }

        if ($result['skipped']) {
            return;
        }

        $this->boletoFailed = $this->boletoFailed || ! $result['ok'];
        $this->boletoMessages[] = $result['message'];
    }

    /** @return Collection<int, FinCharges> */
    private function involved(FinCharges $charge, string $mode): Collection
    {
        $open = FinCharges::where('ref_booking', $charge->ref_booking)->where('status', ChargeStatus::Open)->orderBy('id');

        return match ($mode) {
            self::SINGLE => new Collection([$charge]),
            self::ALL => $open->get(),
            self::MERGE => $open->when($charge->ref_bl,
                fn ($q, $bl) => $q->where('ref_bl', $bl),
                fn ($q) => $q->whereNull('ref_bl'))->get(),
            default => throw new DomainException("Modo de recálculo inválido: {$mode}"),
        };
    }

    /** unir=s: itens e cotações negociadas vão para a IC mais antiga; as demais (e seus documentos) são apagadas. */
    private function merge(Collection $charges): FinCharges
    {
        $target = $charges->first();

        foreach ($charges->slice(1) as $c) {
            $c->items()->update(['ref_charge' => $target->id]);
            $c->customRates()->update(['ref_charge' => $target->id]);

            $files = $c->files()->pluck('ref_file');
            $c->files()->delete();
            CmnFile::whereKey($files)->delete();

            $c->delete();
        }

        return $target;
    }

    /**
     * @param  bool  $recalculateItems  FinCharges::recalcular() (armador permite) — sem ele só o IOF/total é refeito
     * @param  bool  $merging  no "unir" sem recálculo de itens o legado ainda refaz IOF e total
     * @return ?FinCharges null quando a IC foi pulada por cotação desatualizada (só no "Todas")
     */
    private function recalculate(FinCharges $charge, bool $withoutIof, bool $keepIof, User $user, bool $recalculateItems, bool $merging, bool $failOnRates = true): ?FinCharges
    {
        $charge->forceFill([
            'updated_at' => now()->toDateString(),
            'due_date' => $charge->due_date ?? now()->toDateString(),
        ])->save();

        $embarque = $charge->embarque;

        DB::table('transborda')->insert([
            'usuario_id' => 1,
            'embarque_id' => $embarque->embarque_id,
            'data_reg' => now()->toDateString(),
            'descr' => $embarque->impor_expor === 'i' ? 'Payment request resent to Cnee' : 'Payment request resent to Shipper',
            'ref_frase_transborda' => 59,
        ]);

        if (! $recalculateItems) {
            // legado: só esta IC sem recálculo do armador mexe no IOF apenas no "SEM IOF"
            if ($merging || $withoutIof) {
                $this->saveTotals($charge, $withoutIof, false);
            }

            $this->record($charge, $user);

            return $charge;
        }

        if (! $this->rates->upToDate($charge)) {
            if ($failOnRates) {
                throw new DomainException('Não foi possível atualizar a cobrança. Taxas desatualizadas.');
            }

            return null;
        }

        $this->recalculateItems($charge);
        $this->saveTotals($charge, $withoutIof, $keepIof);

        $this->record($charge, $user);

        return $charge;
    }

    /** logRecalculoCobranca + o rastreamento da reserva. */
    private function record(FinCharges $charge, User $user): void
    {
        $embarque = $charge->embarque;
        $justification = $this->justification !== '' ? "Justificativa: {$this->justification}. " : '';

        FinChargesLog::forceCreate([
            'ref_charge' => $charge->id,
            'acao' => 'recalculo',
            'historico' => "{$justification}Cobrança recalculada. Total: {$charge->total_value}; IOF: {$charge->valor_iof}".($this->logExtra !== '' ? "; {$this->logExtra}" : ''),
            'status_anterior' => $this->reopenedFrom ?? $charge->status->value,
            'status_novo' => $charge->status->value,
            'created_at' => now(),
            'created_by' => $user->getKey(),
        ]);

        DB::table('rastreamento')->insert([
            'assunto' => 'Cobranca Recalculada',
            'evento' => 'u',
            'historico' => "A cobranca referente ao embarque {$embarque->booking} foi recalculada pelo usuário {$user->getFilamentName()} em ".now()->format('d/m/Y')
                .($this->justification !== '' ? ". Justificativa: {$this->justification}" : ''),
            'ref_embarque' => $embarque->embarque_id,
            'created_at' => now()->toDateString(),
            'created_time' => now()->format('H:i:s'),
            'created_by' => $user->getKey(),
        ]);
    }

    private function saveTotals(FinCharges $charge, bool $withoutIof, bool $keepIof): void
    {
        $iof = match (true) {
            $withoutIof => 0.0,
            ! $this->iof->applies($charge) => 0.0,
            $keepIof => $charge->valor_iof,
            default => $this->iof->calculated($charge),
        };

        $charge->forceFill([
            'valor_iof' => $iof,
            'total_value' => (float) $charge->items()->sum('item_value') + (float) $iof,
        ])->save();
    }

    /** Recalcula valor unitário, cotação e valor de cada item (compartilhado com o recálculo por serviço). */
    public function recalculateItems(FinCharges $charge): void
    {
        $embarque = $charge->embarque;
        $clientId = ChargeRates::clientId($embarque);
        $bl = $charge->ref_bl ? DB::table('bl')->where('bl_id', $charge->ref_bl)->first() : null;

        foreach ($charge->items()->with('expense.despesa')->get() as $item) {
            $expense = $item->expense;
            $rate = $this->rates->rate($clientId, $expense->ref_currency_sr, $charge);
            $unit = $this->pricing->unitValue($expense);
            $value = $this->pricing->debit($expense, $rate, $unit, $bl);

            if (in_array((int) $expense->ref_expense, ItemPricing::DISCOUNT_EXPENSES, true)) {
                $unit = -abs($unit);
                $value = $value === null ? null : -abs($value);
            }

            $item->forceFill([
                'unitary_value' => $unit,
                'ref_currency' => $expense->ref_currency_sr,
                'current_rate_value' => $rate,
                'item_value' => $value,
            ])->save();
        }
    }
}
