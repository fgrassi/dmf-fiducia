<?php

namespace App\Actions\Contabilidade;

use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * contabilidade/integracao (legado), "Arquivo de integração": lançamentos contábeis (6000 pai e 6100 filhos) da Propar no período.
 *
 * Entram no arquivo a emissão da NFS-e (débito em clientes, crédito na receita), o recebimento (débito no banco, crédito em clientes,
 * um lote por cliente, banco e dia) e o pagamento da ordem do armador com banco pagador (débito no custo, crédito no banco); a ordem
 * "outros" não grava o banco e só gera pendência. A aquisição da capa não entra no arquivo (a conta 2239 saiu na versão 4): só vira
 * pendência a reserva cujo custo não dá para apurar. Despesa administrativa fica de fora, assim como a que a DMF não cobra na IC nem
 * paga na ordem. Cada lançamento que não pode entrar vira uma pendência com o ajuste e o registro a abrir.
 *
 * @phpstan-type Leg array{data:string, debito:string, credito:string, valor:float, historico:string}
 * @phpstan-type Link array{0:'charge'|'booking'|'payment_order'|'other_payment_order', 1:int}
 * @phpstan-type Issue array{tipo:string, referencia:string, motivo:string, data:string, cliente:string, reserva:string, documento:string, valor:float, ajuste:string, link:?Link}
 */
class AccountingIntegrationFile
{
    /** IC quitada: baixa bancária (1), boleto (2), manual (3). */
    private const SETTLED = [1, 2, 3];

    /** Tamanho dos blocos de ids nas consultas IN (...). */
    private const CHUNK = 400;

    /** @var list<list<Leg>> */
    private array $batches = [];

    /** @var list<Issue> */
    private array $issues = [];

    /** @var array{emissao:int, recebimento:int, pagamento:int, apropriacao:int} */
    private array $counts = ['emissao' => 0, 'recebimento' => 0, 'pagamento' => 0, 'apropriacao' => 0];

    /** @var array<string, mixed> filtro de empresa/grupo da consulta atual */
    private array $filter = [];

    /** Arquivo só com a emissão das notas do período que ainda têm saldo a receber na data final. */
    private bool $openOnly = false;

    private IntegrationFileWriter $writer;

    public function __construct()
    {
        $this->writer = new IntegrationFileWriter;
    }

    /**
     * @param  array{data_ini?: ?string, data_fim?: ?string, pessoa_id?: mixed, grupo_empresa_id?: mixed, conteudo?: ?string}  $input
     * @return array{rows: list<Issue>, totals: array<string, float>, file: string, file_name: string, line_count: int, counts: array<string, int>}
     *
     * @throws DomainException período inválido
     */
    public function __invoke(array $input): array
    {
        [$start, $end] = ReportPeriod::parse($input);

        $this->filter = $input;
        $this->openOnly = ($input['conteudo'] ?? '') === 'abertas';
        $this->batches = $this->issues = [];
        $this->counts = ['emissao' => 0, 'recebimento' => 0, 'pagamento' => 0, 'apropriacao' => 0];

        $invoices = $this->invoices($start, $end);

        $this->issuances($invoices);

        if (! $this->openOnly) {
            $this->receipts($start, $end);
            $this->payments($start, $end);
            $this->acquisitions($invoices);
        }

        usort($this->issues, fn (array $a, array $b) => strcmp($a['tipo'], $b['tipo']) ?: strcmp($a['data'], $b['data']) ?: strcmp($a['reserva'], $b['reserva']));

        $file = $this->writer->render($this->batches);

        return [
            'rows' => $this->issues,
            'totals' => ['valor' => round(array_sum(array_column($this->issues, 'valor')), 2)],
            'file' => $file,
            'file_name' => ($this->openOnly ? 'lancamentos_abertas_' : 'lancamentos_').str_replace('-', '', $start).'_'.str_replace('-', '', $end).'.txt',
            'line_count' => substr_count($file, "\n"),
            'counts' => $this->counts,
        ];
    }

    /**
     * Emissão da NFS-e: débito em clientes e crédito na receita da operação.
     *
     * @param  list<array<string, mixed>>  $invoices
     */
    private function issuances(array $invoices): void
    {
        foreach ($invoices as $invoice) {
            $reference = 'NOTA FISCAL '.$invoice['nf_numero'].' reserva '.$invoice['booking'];
            $account = IntegrationAccounts::revenue($invoice['impor_expor']);

            if ($account === '') {
                $this->issue('Emissão', $reference, 'Reserva sem importação ou exportação.', $this->invoiceDetail($invoice, $invoice['valor'], 'Informar importação ou exportação na reserva.', 'NOTA FISCAL '.$invoice['nf_numero']));

                continue;
            }

            if ($invoice['valor'] <= 0.01) {
                continue;
            }

            $history = 'NOTA FISCAL Nº '.$invoice['nf_numero'].' '.$invoice['cliente'];

            $this->accept('emissao', 'Emissão', $reference, [
                $this->leg($invoice['nf_data'], IntegrationAccounts::CLIENTS, '', $invoice['valor'], $history),
                $this->leg($invoice['nf_data'], '', $account, $invoice['valor'], $history),
            ]);
        }
    }

    /** Recebimento: débito no banco da DMF e crédito em clientes, um lote por cliente, banco e dia. */
    private function receipts(string $start, string $end): void
    {
        $groups = [];

        foreach ($this->receivedCharges() as $charge) {
            $date = $this->effectivePaymentDate($charge['status'], $charge['payment_date'], $charge['due_date']);

            if ($date === '' || $date < $start || $date > $end) {
                continue;
            }

            $value = round((float) $charge['received_value'], 2);

            if ($value <= 0.01) {
                $value = round((float) $charge['total_value'] - (float) $charge['discount'], 2);
            }

            if ($value <= 0.01) {
                continue;
            }

            $key = $charge['cliente_id'].'|'.$charge['ref_bank'].'|'.$date;
            $groups[$key] ??= ['data' => $date, 'cliente' => $charge['cliente'], 'bank_name' => $charge['bank_name'], 'bank_number' => $charge['bank_number'], 'reservas' => [], 'nfs' => [], 'itens' => []];
            $groups[$key]['itens'][] = ['charge_id' => $charge['charge_id'], 'booking' => $charge['booking'], 'nf_numero' => $charge['nf_numero'], 'valor' => $value, 'sem_data_pagamento' => $this->date($charge['payment_date']) === ''];

            if ($charge['booking'] !== '' && ! in_array($charge['booking'], $groups[$key]['reservas'], true)) {
                $groups[$key]['reservas'][] = $charge['booking'];
            }

            if ($charge['nf_numero'] !== '' && ! in_array($charge['nf_numero'], $groups[$key]['nfs'], true)) {
                $groups[$key]['nfs'][] = $charge['nf_numero'];
            }
        }

        foreach ($groups as $group) {
            $bankAccount = IntegrationAccounts::bank($group['bank_name'], $group['bank_number']);

            if ($bankAccount === '') {
                foreach ($group['itens'] as $item) {
                    $this->issue('Recebimento', 'IC '.$item['charge_id'], 'Cobrança sem banco do recebimento.', [
                        'data' => $group['data'],
                        'cliente' => $group['cliente'],
                        'reserva' => $item['booking'],
                        'documento' => 'NF '.($item['nf_numero'] !== '' ? $item['nf_numero'] : '(sem número)'),
                        'valor' => $item['valor'],
                        'ajuste' => $item['sem_data_pagamento']
                            ? 'Na cobrança, em Baixa manual, clique em Data de pagamento e em Banco. A data usada aqui foi o vencimento.'
                            : 'Na cobrança, em Baixa manual, clique em Banco e informe o banco do recebimento.',
                        'link' => ['charge', $item['charge_id']],
                    ]);
                }

                continue;
            }

            $legs = array_map(fn (array $item) => $this->leg(
                $group['data'],
                '',
                IntegrationAccounts::CLIENTS,
                $item['valor'],
                'RECEBIMENTO DE '.$group['cliente'].' REF RESERVA '.($item['booking'] !== '' ? $item['booking'] : '(sem reserva)').' NF Nº '.($item['nf_numero'] !== '' ? $item['nf_numero'] : '(sem NF)'),
            ), $group['itens']);

            array_unshift($legs, $this->leg(
                $group['data'],
                $bankAccount,
                '',
                round(array_sum(array_column($group['itens'], 'valor')), 2),
                'RECEBIMENTO DE '.$group['cliente'].' REF RESERVA '.($group['reservas'] ? implode(' ', $group['reservas']) : '(sem reserva)').' NF Nº '.($group['nfs'] ? implode(' ', $group['nfs']) : '(sem NF)'),
            ));

            $this->accept('recebimento', 'Recebimento', 'Recebimento '.$group['cliente'].' '.$this->brazilianDate($group['data']), $legs);
        }
    }

    /**
     * Pagamento das ordens do período: crédito no banco pagador e débito no custo de cada operação. Sem banco (ou sem conta dele na
     * Propar) vira pendência. A diferença em R$ sobre o principal vira lançamento de variação cambial (ativa 438, passiva 437).
     */
    private function payments(string $start, string $end): void
    {
        $orders = [];

        foreach ([...$this->shipOwnerPayments($start, $end), ...$this->otherPayments($start, $end)] as $row) {
            $key = $row['origem'].'-'.$row['ordem_id'];
            $orders[$key] ??= ['ordem_id' => $row['ordem_id'], 'origem' => $row['origem'], 'data' => $row['data'], 'fornecedor' => $row['fornecedor'], 'bank_name' => $row['bank_name'], 'bank_number' => $row['bank_number'], 'itens' => []];
            $orders[$key]['fornecedor'] = $orders[$key]['fornecedor'] !== '' ? $orders[$key]['fornecedor'] : $row['fornecedor'];
            $orders[$key]['itens'][] = $row;
        }

        foreach ($orders as $order) {
            $total = round(array_sum(array_column($order['itens'], 'valor')), 2);

            if ($total <= 0.01) {
                continue;
            }

            $supplier = $order['fornecedor'] !== '' ? $order['fornecedor'] : 'FORNECEDOR';
            $prefix = $order['origem'] === 'armador' ? 'OP armador ' : 'OP outros ';
            $bookings = array_values(array_unique(array_map(fn (array $item) => $item['booking'] !== '' ? $item['booking'] : '(sem reserva)', $order['itens'])));
            $detail = [
                'data' => $order['data'],
                'cliente' => $supplier,
                'reserva' => implode(' ', $bookings),
                'documento' => $prefix.$order['ordem_id'],
                'valor' => $total,
                'link' => [$order['origem'] === 'armador' ? 'payment_order' : 'other_payment_order', $order['ordem_id']],
            ];
            $reference = $prefix.$order['ordem_id'].' '.$supplier;

            if (array_filter($order['itens'], fn (array $item) => IntegrationAccounts::cost($item['impor_expor']) === '')) {
                $this->issue('Aquisição', $reference, 'Reserva sem importação ou exportação.', [...$detail, 'ajuste' => 'Informar importação ou exportação na reserva.']);

                continue;
            }

            $this->payment($order, $reference, $total, $detail);

            $variation = round(array_sum(array_column($order['itens'], 'variacao')), 2);

            if (abs($variation) > 0.01 && ! IntegrationAccounts::exchangeVariationConfigured()) {
                $this->issue('Variação cambial', $reference, 'Pago diferente do principal em R$. Códigos de variação cambial não configurados.', [...$detail, 'valor' => $variation, 'ajuste' => 'Informar os códigos de variação cambial ativa e passiva para lançar esta diferença.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $detail
     */
    private function payment(array $order, string $reference, float $total, array $detail): void
    {
        $bankAccount = IntegrationAccounts::bank($order['bank_name'], $order['bank_number']);

        if ($bankAccount === '') {
            [$reason, $adjustment] = $order['bank_name'] !== ''
                ? ['Banco pagador sem conta contábil na Propar.', 'O banco '.$order['bank_name'].' não tem código no plano da Propar.']
                : ['Ordem de pagamento sem banco pagador.', 'Informar o banco da DMF de onde saiu o pagamento. Sem nota do fornecedor, a versão 4 credita esse banco.'];

            $this->issue('Pagamento', $reference, $reason, [...$detail, 'ajuste' => $adjustment]);

            return;
        }

        $history = 'CUSTO COM TRANSPORTE REF RESERVA '.$detail['reserva'].' '.$detail['cliente'];
        $byOperation = [];
        $variationByOperation = [];

        foreach ($order['itens'] as $item) {
            $byOperation[$item['impor_expor']] = ($byOperation[$item['impor_expor']] ?? 0) + $item['valor'];
            $variationByOperation[$item['impor_expor']] = ($variationByOperation[$item['impor_expor']] ?? 0) + $item['variacao'];
        }

        $legs = [$this->leg($order['data'], '', $bankAccount, $total, $history)];

        foreach ($byOperation as $operation => $value) {
            $value = round($value, 2);
            $variation = round($variationByOperation[$operation], 2);
            $principal = round($value - $variation, 2);
            $cost = IntegrationAccounts::cost($operation);

            if ($principal > 0.01 && abs($variation) > 0.01 && IntegrationAccounts::exchangeVariationConfigured()) {
                $legs[] = $this->leg($order['data'], $cost, '', $principal, $history);
                $legs[] = $variation > 0.01
                    ? $this->leg($order['data'], IntegrationAccounts::exchangeLoss(), '', $variation, $history)
                    : $this->leg($order['data'], '', IntegrationAccounts::exchangeGain(), abs($variation), $history);
            } else {
                $legs[] = $this->leg($order['data'], $cost, '', $value, $history);
            }
        }

        $this->accept('pagamento', 'Pagamento', $reference, $legs, $detail);
    }

    /**
     * Aquisição da capa: uma por reserva, na data da primeira NFS-e do período. O custo vem da capa do processo ou, sem capa, das
     * despesas da reserva em R$ (moeda estrangeira vale pelo pago na ordem de pagamento). Não entra no arquivo: só vira pendência a reserva sem custo apurável.
     *
     * @param  list<array<string, mixed>>  $invoices
     */
    private function acquisitions(array $invoices): void
    {
        $bookings = [];

        foreach ($invoices as $invoice) {
            if (! isset($bookings[$invoice['embarque_id']]) || $invoice['nf_data'] < $bookings[$invoice['embarque_id']]['nf_data']) {
                $bookings[$invoice['embarque_id']] = $invoice;
            }
        }

        $covers = $this->coverExpenses(array_keys($bookings));
        $expenses = $this->bookingExpenses(array_values(array_filter(array_keys($bookings), fn (int $id) => ($covers[$id] ?? 0) <= 0.01)));

        foreach ($bookings as $id => $invoice) {
            $reference = 'Reserva '.$invoice['booking'];

            if (IntegrationAccounts::cost($invoice['impor_expor']) === '') {
                $this->issue('Apropriação', $reference, 'Reserva sem importação ou exportação.', $this->invoiceDetail($invoice, 0, 'Informar importação ou exportação na reserva.', 'NF '.$invoice['nf_numero']));

                continue;
            }

            $total = $covers[$id] ?? 0;

            if ($total <= 0.01 && isset($expenses[$id])) {
                if ($expenses[$id]['bloqueio'] !== '') {
                    $detail = $this->invoiceDetail($invoice, 0, ($expenses[$id]['ajuste'] ?? '') ?: 'Na ordem de pagamento, informar o valor em R$ desta despesa.', ($expenses[$id]['documento'] ?? '') ?: 'NF '.$invoice['nf_numero']);
                    $this->issue('Apropriação', $reference, $expenses[$id]['bloqueio'], [...$detail, 'link' => $expenses[$id]['link'] ?? $detail['link']]);

                    continue;
                }

                if ($expenses[$id]['so_desligadas']) {
                    continue;
                }

                $total = $expenses[$id]['total'];
            }

            if ($total <= 0.01) {
                $this->issue('Apropriação', $reference, 'Reserva sem despesas em R$ para apropriar.', $this->invoiceDetail($invoice, 0, 'Conferir as despesas da reserva. Sem valor em R$, a apropriação não entra no arquivo.', 'NF '.$invoice['nf_numero']));
            }
        }
    }

    /** O lote entra no arquivo se fechar (diferença até R$ 0,05 vai na última perna de débito); senão vira pendência. */
    private function accept(string $count, string $type, string $reference, array $legs, array $detail = []): void
    {
        $legs = $this->adjustCents($legs);

        if ($legs === null || ! $this->writer->balanced($legs)) {
            $this->issue($type, $reference, 'Lote não fecha (débito diferente do crédito).', [...$detail, 'ajuste' => 'Conferir os valores do lote. Débito e crédito não fecham.']);

            return;
        }

        $this->counts[$count]++;
        $this->batches[] = $legs;
    }

    /**
     * @param  list<Leg>  $legs
     * @return list<Leg>|null
     */
    private function adjustCents(array $legs): ?array
    {
        $legs = array_values(array_filter($legs, fn (array $leg) => $leg['valor'] > 0.009));

        if ($legs === []) {
            return null;
        }

        $debit = array_sum(array_map(fn (array $leg) => $leg['debito'] !== '' ? $leg['valor'] : 0, $legs));
        $credit = array_sum(array_map(fn (array $leg) => $leg['credito'] !== '' ? $leg['valor'] : 0, $legs));
        $difference = round(round($credit, 2) - round($debit, 2), 2);

        if (abs($difference) <= 0.01) {
            return $legs;
        }

        if (abs($difference) > 0.05) {
            return null;
        }

        for ($i = count($legs) - 1; $i >= 0; $i--) {
            if ($legs[$i]['debito'] !== '') {
                $legs[$i]['valor'] = round($legs[$i]['valor'] + $difference, 2);

                return $legs;
            }
        }

        return null;
    }

    /** @return Leg */
    private function leg(string $date, string $debit, string $credit, float $value, string $history): array
    {
        return ['data' => $date, 'debito' => $debit, 'credito' => $credit, 'valor' => round($value, 2), 'historico' => $history];
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function invoiceDetail(array $invoice, float $value, string $adjustment, string $document): array
    {
        return ['data' => $invoice['nf_data'], 'cliente' => $invoice['cliente'], 'reserva' => $invoice['booking'], 'documento' => $document, 'valor' => $value, 'ajuste' => $adjustment, 'link' => ['booking', $invoice['embarque_id']]];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function issue(string $type, string $reference, string $reason, array $detail = []): void
    {
        $issue = ['tipo' => $type, 'referencia' => $reference, 'motivo' => $reason, 'data' => '', 'cliente' => '', 'reserva' => '', 'documento' => '', 'valor' => 0.0, 'ajuste' => '', 'link' => null, ...$detail];
        $issue['valor'] = round((float) $issue['valor'], 2);

        $this->issues[] = $issue;
    }

    /**
     * NFS-e autorizadas emitidas no período, a mais recente de cada cobrança.
     *
     * @return list<array<string, mixed>>
     */
    private function invoices(string $start, string $end): array
    {
        $byCharge = [];

        foreach (ClientFilter::apply(DB::table('fin_charges as fc'), $this->filter)
            ->join('embarque as e', 'e.embarque_id', '=', 'fc.ref_booking')
            ->join('fin_charges_nfse as n', fn ($join) => $join->on('n.ref_charge', '=', 'fc.id')->where('n.status', 'autorizada'))
            ->leftJoin('pessoa as p', 'p.pessoa_id', '=', 'e.cliente_id')
            ->get(['fc.id as charge_id', 'fc.total_value', 'fc.discount', 'fc.received_value', 'fc.payment_date', 'fc.due_date', 'fc.status', 'fc.num_nota_fiscal', 'e.embarque_id', 'e.booking', 'e.impor_expor', 'p.nome as cliente_nome', 'n.chave_acesso', 'n.payload_json', 'n.created_at as nfse_created_at']) as $row) {
            $date = NfseInvoice::issueDate($row->payload_json, $row->nfse_created_at);

            if ($date === null || $date < $start || $date > $end || $date <= ($byCharge[$row->charge_id]['nf_data'] ?? '')) {
                continue;
            }

            $value = $this->openOnly ? ChargeBalance::openAt($row, $end) : round((float) $row->total_value - (float) $row->discount, 2);

            if ($this->openOnly && $value <= 0.01) {
                continue;
            }

            $byCharge[$row->charge_id] = [
                'charge_id' => (int) $row->charge_id,
                'embarque_id' => (int) $row->embarque_id,
                'booking' => trim((string) $row->booking),
                'impor_expor' => strtolower(trim((string) $row->impor_expor)),
                'cliente' => trim((string) $row->cliente_nome) ?: '(sem cliente)',
                'nf_data' => $date,
                'nf_numero' => NfseInvoice::number($row->chave_acesso, $row->num_nota_fiscal),
                'valor' => $value,
            ];
        }

        return array_values($byCharge);
    }

    /**
     * Cobranças quitadas (uma linha por cobrança; o número da NF vem da primeira NFS-e autorizada que tiver).
     *
     * @return list<array<string, mixed>>
     */
    private function receivedCharges(): array
    {
        $charges = [];

        foreach (ClientFilter::apply(DB::table('fin_charges as fc'), $this->filter)
            ->join('embarque as e', 'e.embarque_id', '=', 'fc.ref_booking')
            ->leftJoin('pessoa as p', 'p.pessoa_id', '=', 'e.cliente_id')
            ->leftJoin('cmn_banks as b', 'b.id', '=', 'fc.ref_bank')
            ->leftJoin('fin_charges_nfse as n', fn ($join) => $join->on('n.ref_charge', '=', 'fc.id')->where('n.status', 'autorizada'))
            ->whereIn('fc.status', self::SETTLED)
            ->get(['fc.id as charge_id', 'fc.total_value', 'fc.discount', 'fc.received_value', 'fc.payment_date', 'fc.due_date', 'fc.status', 'fc.ref_bank', 'fc.num_nota_fiscal', 'e.cliente_id', 'e.booking', 'p.nome as cliente_nome', 'b.name as bank_name', 'b.bank_number', 'n.chave_acesso']) as $row) {
            $number = NfseInvoice::number($row->chave_acesso, $row->num_nota_fiscal);

            $charges[$row->charge_id] ??= [
                'charge_id' => (int) $row->charge_id,
                'status' => (int) $row->status,
                'payment_date' => $row->payment_date,
                'due_date' => $row->due_date,
                'total_value' => $row->total_value,
                'discount' => $row->discount,
                'received_value' => $row->received_value,
                'ref_bank' => (int) $row->ref_bank,
                'cliente_id' => (int) $row->cliente_id,
                'booking' => trim((string) $row->booking),
                'cliente' => trim((string) $row->cliente_nome) ?: '(sem cliente)',
                'bank_name' => trim((string) $row->bank_name),
                'bank_number' => trim((string) $row->bank_number),
                'nf_numero' => $number,
            ];

            if ($charges[$row->charge_id]['nf_numero'] === '' && $number !== '') {
                $charges[$row->charge_id]['nf_numero'] = $number;
            }
        }

        return array_values($charges);
    }

    /** O dia do pagamento; na baixa manual sem data vale o vencimento. */
    private function effectivePaymentDate(int $status, mixed $paymentDate, mixed $dueDate): string
    {
        return $this->date($paymentDate) ?: ($status === 3 ? $this->date($dueDate) : '');
    }

    private function date(mixed $value): string
    {
        return (string) NfseInvoice::date($value);
    }

    private function brazilianDate(string $ymd): string
    {
        return $this->writer->brazilianDate($ymd);
    }

    /**
     * Itens das ordens de pagamento ao armador pagas no período.
     *
     * @return list<array<string, mixed>>
     */
    private function shipOwnerPayments(string $start, string $end): array
    {
        return $this->normalizePayments(DB::select("SELECT fpo.id AS ordem_id, fpo.payment_date, fpoi.item_value AS valor, e.booking, e.impor_expor, a.nome AS fornecedor, cb.name AS bank_name, cb.bank_number,
                   fev.buying_rate, fev.br_min, fev.ref_currency_br, fe.ref_unity, e.qtd_bl, {$this->quantityFactor()} AS fator
              FROM fin_payment_order_items fpoi
             INNER JOIN fin_payment_orders fpo ON fpo.id = fpoi.ref_payment_order
             INNER JOIN fin_expenses_values fev ON fev.id = fpoi.ref_expense
             INNER JOIN fin_expenses fe ON fe.id = fev.ref_expense
             INNER JOIN embarque e ON e.embarque_id = fev.ref_embarque
              LEFT JOIN armador a ON a.armador_id = fpo.ref_armador
              LEFT JOIN cmn_banks cb ON cb.id = fpo.ref_banco
             WHERE fpo.status = 1
               AND fpo.payment_date >= ? AND fpo.payment_date <= ? AND fpo.payment_date <> '0000-00-00'
               AND NOT EXISTS (SELECT 1 FROM fin_payment_order_items_disabled fpoid
                                WHERE fpoid.ref_fin_payment_order = fpoi.ref_payment_order AND fpoid.ref_expense = fpoi.ref_expense AND fpoid.status = 0)
               AND {$this->mediatedExpense('armador')}".ClientFilter::sql($this->filter), [$start, $end]), 'armador');
    }

    /**
     * Itens das ordens de pagamento "outros" pagas no período (o fornecedor é o último recebedor da instrução).
     *
     * @return list<array<string, mixed>>
     */
    private function otherPayments(string $start, string $end): array
    {
        return $this->normalizePayments(DB::select("SELECT op.ordem_pagamento_id AS ordem_id, op.payment_date, opi.item_value AS valor, e.booking, e.impor_expor,
                   (SELECT ipo.recebedor FROM instrucao_pagamento_outros ipo
                     WHERE ipo.ordem_pagamento_id = op.ordem_pagamento_id AND ipo.recebedor IS NOT NULL AND ipo.recebedor <> ''
                     ORDER BY ipo.instrucao_pagamento_outros_id DESC LIMIT 1) AS fornecedor,
                   fev.buying_rate, fev.br_min, fev.ref_currency_br, fe.ref_unity, e.qtd_bl, {$this->quantityFactor()} AS fator
              FROM ordem_pagamento_item opi
             INNER JOIN ordem_pagamento op ON op.ordem_pagamento_id = opi.ordem_pagamento_id
             INNER JOIN fin_expenses_values fev ON fev.id = opi.ref_expense
             INNER JOIN fin_expenses fe ON fe.id = fev.ref_expense
             INNER JOIN embarque e ON e.embarque_id = fev.ref_embarque
             WHERE op.status = 1
               AND op.payment_date >= ? AND op.payment_date <= ? AND op.payment_date <> '0000-00-00'
               AND {$this->mediatedExpense('outros')}".ClientFilter::sql($this->filter), [$start, $end]), 'outros');
    }

    /** Quantidade que multiplica a taxa: por contêiner (unidade 2) é a soma da mercadoria do equipamento da despesa; senão 1. */
    private function quantityFactor(): string
    {
        return 'CASE WHEN fe.ref_unity = 2 THEN COALESCE((SELECT SUM(m.quantidade) FROM mercadoria m WHERE m.embarque_id = e.embarque_id
                AND (fev.ref_equipment IS NULL OR fev.ref_equipment = 0 OR m.tipo_container_id = fev.ref_equipment)), 0) ELSE 1 END';
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function normalizePayments(array $rows, string $origin): array
    {
        $payments = [];

        foreach ($rows as $row) {
            $value = round((float) $row->valor, 2);
            $date = $this->date($row->payment_date);

            if ($value > 0.01 && $date !== '') {
                $payments[] = [
                    'origem' => $origin,
                    'ordem_id' => (int) $row->ordem_id,
                    'data' => $date,
                    'booking' => trim((string) $row->booking),
                    'impor_expor' => strtolower(trim((string) $row->impor_expor)),
                    'fornecedor' => trim((string) $row->fornecedor),
                    'bank_name' => trim((string) ($row->bank_name ?? '')),
                    'bank_number' => trim((string) ($row->bank_number ?? '')),
                    'valor' => $value,
                    'variacao' => $this->variation($row, $value),
                ];
            }
        }

        return $payments;
    }

    /** Pago menos o principal em R$ (taxa de compra × quantidade, respeitado o mínimo). Moeda estrangeira não calcula variação. */
    private function variation(object $row, float $paid): float
    {
        if ((int) $row->ref_currency_br !== 1) {
            return 0.0;
        }

        $principal = round((float) $row->buying_rate * $this->factor($row), 2);

        if ((float) $row->br_min > 0 && $principal < (float) $row->br_min) {
            $principal = (float) $row->br_min;
        }

        return round($paid - $principal, 2);
    }

    /** Unidade 1 (por BL) multiplica pela quantidade de BL; as demais, pela quantidade calculada na consulta. */
    private function factor(object $row): float
    {
        $factor = (int) $row->ref_unity === 1 ? (float) $row->qtd_bl : (float) $row->fator;

        return $factor > 0 ? $factor : 1.0;
    }

    /**
     * Despesa que a DMF cobra na IC ou paga na ordem (aliases: e = embarque, fev = fin_expenses_values). IC e ordem do armador só
     * com due to armador: importação CC e PA; exportação PP e PA, ou qualquer tipo em EXW e FCA. Ordem outros: importação marítima
     * ou aérea CC e PA; seguro, desembaraço, rodoviário e exportação sem filtrar o tipo.
     */
    private function mediatedExpense(string $origin = ''): string
    {
        $shipOwner = "(fev.ref_due_to = 3 AND ((e.impor_expor = 'i' AND fev.billing IN ('c','a'))
            OR (e.impor_expor = 'e' AND (e.incoterm_id IN (1, 2) OR fev.billing IN ('p','a')))
            OR e.impor_expor IS NULL OR e.impor_expor NOT IN ('i','e')))";
        $other = "(fev.ref_due_to IS NOT NULL AND fev.ref_due_to NOT IN (1, 3, 10) AND (e.impor_expor IS NULL OR e.impor_expor <> 'i'
            OR e.tipo_embarque IN ('s','d','r') OR fev.billing IN ('c','a')))";

        return match ($origin) {
            'armador' => $shipOwner,
            'outros' => $other,
            default => "({$shipOwner} OR {$other})",
        };
    }

    /** Custo da reserva: due to DMF (7) é receita da própria DMF, como a comissão do agente. */
    private function accountingCost(): string
    {
        return "({$this->mediatedExpense()} AND fev.ref_due_to <> 7)";
    }

    /**
     * Despesas desligadas na ordem (isenção ou disputa): todos os itens delas, em ordens não canceladas, estão OFF. No armador o
     * OFF é fin_payment_order_items_disabled.status = 0; em outros é o item sem status 1.
     *
     * @param  list<int>  $expenseIds
     * @return array<int, true>
     */
    private function disabledExpenses(array $expenseIds): array
    {
        $disabled = [];

        foreach (array_chunk($expenseIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));

            foreach (DB::select("SELECT linhas.fev_id FROM (
                    SELECT fpoi.ref_expense AS fev_id, CASE WHEN fpoid.id IS NULL OR fpoid.status <> 0 THEN 1 ELSE 0 END AS ligado
                      FROM fin_payment_order_items fpoi
                     INNER JOIN fin_payment_orders fpo ON fpo.id = fpoi.ref_payment_order AND fpo.status <> 2
                      LEFT JOIN fin_payment_order_items_disabled fpoid
                             ON fpoid.ref_fin_payment_order = fpoi.ref_payment_order AND fpoid.ref_expense = fpoi.ref_expense
                     WHERE fpoi.ref_expense IN ({$in})
                     UNION ALL
                    SELECT opi.ref_expense AS fev_id, CASE WHEN opi.status = 1 THEN 1 ELSE 0 END AS ligado
                      FROM ordem_pagamento_item opi
                     INNER JOIN ordem_pagamento op ON op.ordem_pagamento_id = opi.ordem_pagamento_id AND op.status <> 2
                     WHERE opi.ref_expense IN ({$in})
                ) linhas GROUP BY linhas.fev_id HAVING SUM(linhas.ligado) = 0") as $row) {
                $disabled[(int) $row->fev_id] = true;
            }
        }

        return $disabled;
    }

    /**
     * Total das despesas da capa do processo por reserva, sem FIDUCIA e só valores acima de R$ 0,01.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, float>
     */
    private function coverExpenses(array $bookingIds): array
    {
        $totals = [];

        foreach (array_chunk($bookingIds, self::CHUNK) as $chunk) {
            $rows = DB::table('capa_processo as cp')
                ->join('capa_processo_despesa_item as cpdi', 'cpdi.capa_processo_id', '=', 'cp.capa_process_id')
                ->join('fin_expenses_values as fev', 'fev.id', '=', 'cpdi.fin_expenses_values_id')
                ->join('embarque as e', 'e.embarque_id', '=', 'cp.embarque_id')
                ->whereIn('cp.embarque_id', $chunk)
                ->whereRaw($this->accountingCost())
                ->get(['cp.embarque_id', 'fev.id as fev_id', 'cpdi.nome', 'cpdi.valor']);
            $disabled = $this->disabledExpenses($rows->pluck('fev_id')->all());

            foreach ($rows as $row) {
                if (! isset($disabled[$row->fev_id]) && ! $this->isFiducia($row->nome) && round((float) $row->valor, 2) > 0.01) {
                    $totals[(int) $row->embarque_id] = round(($totals[(int) $row->embarque_id] ?? 0) + (float) $row->valor, 2);
                }
            }
        }

        return $totals;
    }

    /**
     * Despesas das reservas sem capa: o total, ou o motivo de não dar para somá-las. Despesa em moeda estrangeira vale pelo R$ pago na
     * ordem de pagamento; sem pago, a falta de ordem, a ordem ainda aberta (sem data de pagamento) ou a falta do valor em R$ bloqueia
     * a reserva. `so_desligadas`: a reserva só tem despesa desligada, então não vira pendência.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, array{bloqueio:string, total:float, so_desligadas:bool, ajuste?:string, documento?:string, link?:array}>
     */
    private function bookingExpenses(array $bookingIds): array
    {
        $result = [];

        foreach (array_chunk($bookingIds, self::CHUNK) as $chunk) {
            $totals = [];
            $foreign = [];

            $rows = DB::select("SELECT fev.ref_embarque AS embarque_id, fev.id AS fev_id, fe.name AS despesa_nome, fev.buying_rate, fev.br_min, fev.ref_currency_br,
                       fe.ref_unity, e.qtd_bl, {$this->quantityFactor()} AS fator
                  FROM fin_expenses_values fev
                 INNER JOIN fin_expenses fe ON fe.id = fev.ref_expense
                 INNER JOIN embarque e ON e.embarque_id = fev.ref_embarque
                 WHERE fev.ref_embarque IN (".implode(',', array_map('intval', $chunk)).") AND COALESCE(fev.buying_rate, 0) > 0
                   AND {$this->accountingCost()}");
            $disabled = $this->disabledExpenses(array_column($rows, 'fev_id'));
            $sawDisabled = $sawEnabled = [];

            foreach ($rows as $row) {
                if (isset($disabled[$row->fev_id])) {
                    $sawDisabled[(int) $row->embarque_id] = true;

                    continue;
                }

                $sawEnabled[(int) $row->embarque_id] = true;

                if ($this->isFiducia($row->despesa_nome)) {
                    continue;
                }

                $cost = max((float) $row->buying_rate * $this->factor($row), (float) $row->br_min);

                if ((int) $row->ref_currency_br !== 1) {
                    if ($cost > 0.01) {
                        $foreign[] = ['embarque_id' => (int) $row->embarque_id, 'fev_id' => (int) $row->fev_id, 'nome' => trim((string) $row->despesa_nome) ?: 'DESPESA'];
                    }

                    continue;
                }

                $totals[(int) $row->embarque_id] = ($totals[(int) $row->embarque_id] ?? 0) + (round($cost, 2) > 0.01 ? round($cost, 2) : 0);
            }

            $paid = $this->paidByExpense(array_column($foreign, 'fev_id'));
            $withoutValue = $openOrder = [];

            foreach ($foreign as $expense) {
                $payment = $paid[$expense['fev_id']] ?? null;

                if (($payment['pago'] ?? 0) > 0.01) {
                    $totals[$expense['embarque_id']] = ($totals[$expense['embarque_id']] ?? 0) + round($payment['pago'], 2);
                } elseif ($payment['aberta'] ?? null) {
                    $openOrder[$expense['embarque_id']] ??= $payment['aberta'];
                } else {
                    $withoutValue[$expense['embarque_id']] ??= ['nome' => $expense['nome'], 'sem_ordem' => $payment === null];
                }
            }

            foreach ($chunk as $id) {
                $missing = $withoutValue[$id] ?? null;
                $order = $openOrder[$id] ?? null;

                $result[$id] = ['total' => 0.0, 'so_desligadas' => false, ...match (true) {
                    $missing !== null && $missing['sem_ordem'] => [
                        'bloqueio' => 'Não há ordem de pagamento associada à despesa '.$missing['nome'].'.',
                        'ajuste' => 'Incluir a despesa em uma ordem de pagamento.',
                    ],
                    $missing !== null => ['bloqueio' => 'Despesa '.$missing['nome'].' em moeda estrangeira sem valor em R$ na ordem de pagamento.'],
                    $order !== null => [
                        'bloqueio' => 'Ordem de pagamento '.$order['ordem_id'].' consta como Aberta, sem data de pagamento.',
                        'ajuste' => 'Informar a data de pagamento e alterar o status para Paga.',
                        'documento' => ($order['origem'] === 'armador' ? 'OP armador ' : 'OP outros ').$order['ordem_id'],
                        'link' => [$order['origem'] === 'armador' ? 'payment_order' : 'other_payment_order', $order['ordem_id']],
                    ],
                    default => [
                        'bloqueio' => '',
                        'total' => round($totals[$id] ?? 0, 2),
                        'so_desligadas' => isset($sawDisabled[$id]) && ! isset($sawEnabled[$id]),
                    ],
                }];
            }
        }

        return $result;
    }

    /**
     * R$ já pago por despesa nas ordens de pagamento e, se alguma ainda está aberta, a referência dela.
     *
     * @param  list<int>  $expenseIds
     * @return array<int, array{pago:float, aberta:?array{ordem_id:int, origem:string}}>
     */
    private function paidByExpense(array $expenseIds): array
    {
        $paid = [];

        foreach (array_chunk($expenseIds, self::CHUNK) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));

            foreach (DB::select("SELECT fpoi.ref_expense AS fev_id, fpo.id AS ordem_id, fpo.status AS status, fpo.payment_date AS payment_date, SUM(fpoi.item_value) AS pago, 'armador' AS origem
                  FROM fin_payment_order_items fpoi
                 INNER JOIN fin_payment_orders fpo ON fpo.id = fpoi.ref_payment_order
                 WHERE fpo.status <> 2 AND fpoi.ref_expense IN ({$in})
                   AND NOT EXISTS (SELECT 1 FROM fin_payment_order_items_disabled fpoid
                                    WHERE fpoid.ref_fin_payment_order = fpoi.ref_payment_order AND fpoid.ref_expense = fpoi.ref_expense AND fpoid.status = 0)
                 GROUP BY fpoi.ref_expense, fpo.id, fpo.status, fpo.payment_date
                 UNION ALL
                SELECT opi.ref_expense AS fev_id, op.ordem_pagamento_id AS ordem_id, op.status AS status, op.payment_date AS payment_date, SUM(opi.item_value) AS pago, 'outros' AS origem
                  FROM ordem_pagamento_item opi
                 INNER JOIN ordem_pagamento op ON op.ordem_pagamento_id = opi.ordem_pagamento_id
                 WHERE op.status <> 2 AND opi.status = 1 AND opi.ref_expense IN ({$in})
                 GROUP BY opi.ref_expense, op.ordem_pagamento_id, op.status, op.payment_date") as $row) {
                $paid[(int) $row->fev_id] ??= ['pago' => 0.0, 'aberta' => null];

                if ((float) $row->pago <= 0.01) {
                    continue;
                }

                if ((int) $row->status === 1 && $this->date($row->payment_date) !== '') {
                    $paid[(int) $row->fev_id]['pago'] += (float) $row->pago;
                } elseif ((int) $row->status === 0) {
                    $paid[(int) $row->fev_id]['aberta'] ??= ['ordem_id' => (int) $row->ordem_id, 'origem' => $row->origem];
                }
            }
        }

        return $paid;
    }

    private function isFiducia(mixed $name): bool
    {
        return str_contains(IntegrationAccounts::withoutAccents((string) $name), 'FIDUCIA');
    }
}
