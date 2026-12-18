<?php

namespace Tests\Feature\Actions\Contabilidade;

use App\Actions\Contabilidade\AccountingIntegrationFile;
use App\Actions\Contabilidade\IntegrationAccounts;
use App\Actions\Contabilidade\IntegrationFileWriter;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AccountingIntegrationFileTest extends TestCase
{
    use LegacySchema;

    private const PERIOD = ['data_ini' => '2026-10-01', 'data_fim' => '2026-10-31'];

    public function test_the_period_is_required(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Informe a data inicial e a data final.');

        app(AccountingIntegrationFile::class)(['data_ini' => '2026-10-01']);
    }

    public function test_the_issuance_and_the_receipt_of_a_charge_go_into_the_file(): void
    {
        DB::table('cmn_banks')->insert(['id' => 1, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1]);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->charge(1, 1, ['total_value' => 1000, 'discount' => 100, 'received_value' => 900, 'status' => 1, 'payment_date' => '2026-10-20', 'ref_bank' => 1], '2026-10-10', $this->key('123'));

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        // sem capa nem despesas, a reserva só gera a pendência de apropriação
        $this->assertSame(['Apropriação'], array_column($result['rows'], 'tipo'));
        $this->assertSame(['emissao' => 1, 'recebimento' => 1, 'pagamento' => 0, 'apropriacao' => 0], $result['counts']);
        $this->assertSame('lancamentos_20261001_20261031.txt', $result['file_name']);
        $this->assertSame(7, $result['line_count']);
        $this->assertSame(implode("\r\n", [
            '|0000|07052088000134|',
            '|6000|V||||',
            '|6100|10/10/2026|2018||900,00||NOTA FISCAL N. 123 Cliente A|||',
            '|6100|10/10/2026||2226|900,00||NOTA FISCAL N. 123 Cliente A|||',
            '|6000|V||||',
            '|6100|20/10/2026|1104||900,00||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 NF N. 123|||',
            '|6100|20/10/2026||2018|900,00||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 NF N. 123|||',
        ])."\r\n", $result['file']);
    }

    public function test_receipts_of_the_same_client_bank_and_day_share_one_batch(): void
    {
        DB::table('cmn_banks')->insert(['id' => 1, 'name' => 'Sicredi', 'bank_number' => '', 'created_by' => 1]);
        $this->booking(1, 'BKG-1', 'Cliente A', 'e');
        $this->booking(2, 'BKG-2', 'Cliente A', 'e', clientId: 1);
        $this->charge(1, 1, ['total_value' => 100, 'status' => 2, 'payment_date' => '2026-10-20', 'ref_bank' => 1], '2026-09-10', null, 'NF-1');
        $this->charge(2, 2, ['total_value' => 50.5, 'status' => 1, 'payment_date' => '2026-10-20', 'ref_bank' => 1], '2026-09-11', null, 'NF-2');

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $this->assertSame(1, $result['counts']['recebimento']);
        $this->assertStringContainsString('|6100|20/10/2026|1102||150,50||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 BKG-2 NF N. NF-1 NF-2|||', $result['file']);
        $this->assertSame(3, substr_count($result['file'], '|6100|'));
    }

    public function test_a_receipt_without_bank_is_an_issue_and_a_manual_settlement_without_date_uses_the_due_date(): void
    {
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->charge(1, 1, ['total_value' => 80, 'status' => 3, 'due_date' => '2026-10-15'], '2026-09-10', null, 'NF-1');
        $this->charge(2, 1, ['total_value' => 60, 'status' => 1, 'payment_date' => '2026-10-16'], '2026-09-10', null, 'NF-2');

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $this->assertSame('', $result['file']);
        $this->assertSame([
            ['Recebimento', '2026-10-15', 'Cobrança sem banco do recebimento.', 80.0, ['charge', 1], 'Na cobrança, em Baixa manual, clique em Data de pagamento e em Banco. A data usada aqui foi o vencimento.'],
            ['Recebimento', '2026-10-16', 'Cobrança sem banco do recebimento.', 60.0, ['charge', 2], 'Na cobrança, em Baixa manual, clique em Banco e informe o banco do recebimento.'],
        ], array_map(fn (array $row) => [$row['tipo'], $row['data'], $row['motivo'], $row['valor'], $row['link'], $row['ajuste']], $result['rows']));
        $this->assertSame(['valor' => 140.0], $result['totals']);
    }

    public function test_an_invoice_on_a_booking_without_operation_is_an_issue(): void
    {
        $this->booking(1, 'BKG-1', 'Cliente A', '');
        $this->charge(1, 1, ['total_value' => 70, 'status' => 0], '2026-10-10', null, 'NF-1');

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $issuance = collect($result['rows'])->firstWhere('tipo', 'Emissão');

        $this->assertSame('', $result['file']);
        $this->assertSame(['Reserva sem importação ou exportação.', 70.0, ['booking', 1]], [$issuance['motivo'], $issuance['valor'], $issuance['link']]);
    }

    public function test_the_difference_between_paid_and_principal_goes_into_the_exchange_variation_accounts(): void
    {
        DB::table('cmn_banks')->insert(['id' => 1, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1]);
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'THC', 'ref_unity' => 1]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'Maersk']);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i', qtdBl: 2);
        $this->expense(1, 1, ['ref_currency_br' => 1, 'billing' => 'c']);
        $this->order(7, 1, [1 => 230], ['ref_banco' => 1]);
        $this->order(8, 1, [1 => 180], ['ref_banco' => 1, 'payment_date' => '2026-10-06']);

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $history = 'CUSTO COM TRANSPORTE REF RESERVA BKG-1 Maersk';
        $this->assertSame(implode("\r\n", [
            '|0000|07052088000134|',
            '|6000|V||||',
            "|6100|05/10/2026||1104|230,00||{$history}|||",
            "|6100|05/10/2026|2228||200,00||{$history}|||",
            "|6100|05/10/2026|437||30,00||{$history}|||",
            '|6000|V||||',
            "|6100|06/10/2026||1104|180,00||{$history}|||",
            "|6100|06/10/2026|2228||200,00||{$history}|||",
            "|6100|06/10/2026||438|20,00||{$history}|||",
        ])."\r\n", $result['file']);
        $this->assertSame([], array_values(array_filter($result['rows'], fn (array $row) => $row['tipo'] === 'Variação cambial')));
    }

    public function test_the_open_only_file_has_just_the_issuance_of_the_invoices_with_a_balance_at_the_end_date(): void
    {
        DB::table('cmn_banks')->insert(['id' => 1, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1]);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->booking(2, 'BKG-2', 'Cliente B', 'i');
        $this->charge(1, 1, ['total_value' => 100, 'received_value' => 100, 'status' => 1, 'payment_date' => '2026-10-20', 'ref_bank' => 1], '2026-10-10', null, 'NF-1');
        $this->charge(2, 2, ['total_value' => 100, 'received_value' => 40, 'status' => 0], '2026-10-11', null, 'NF-2');

        $result = app(AccountingIntegrationFile::class)([...self::PERIOD, 'conteudo' => 'abertas']);

        $this->assertSame('lancamentos_abertas_20261001_20261031.txt', $result['file_name']);
        $this->assertSame(['emissao' => 1, 'recebimento' => 0, 'pagamento' => 0, 'apropriacao' => 0], $result['counts']);
        $this->assertSame([], $result['rows']);
        $this->assertSame(implode("\r\n", [
            '|0000|07052088000134|',
            '|6000|V||||',
            '|6100|11/10/2026|2018||60,00||NOTA FISCAL N. NF-2 Cliente B|||',
            '|6100|11/10/2026||2226|60,00||NOTA FISCAL N. NF-2 Cliente B|||',
        ])."\r\n", $result['file']);
    }

    public function test_the_company_and_the_group_filters_restrict_the_file_to_the_clients_of_the_bookings(): void
    {
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->booking(2, 'BKG-2', 'Cliente B', 'i');
        $this->booking(3, 'BKG-3', 'Cliente C', 'i');
        $this->charge(1, 1, ['total_value' => 10, 'status' => 0], '2026-10-10', null, 'NF-1');
        $this->charge(2, 2, ['total_value' => 20, 'status' => 0], '2026-10-10', null, 'NF-2');
        $this->charge(3, 3, ['total_value' => 30, 'status' => 0], '2026-10-10', null, 'NF-3');
        DB::table('grupo_empresa')->insert(['grupo_empresa_id' => 5, 'nome' => 'Grupo X']);
        DB::table('grupo_empresa_membro')->insert([['grupo_empresa_id' => 5, 'pessoa_id' => 2, 'created_by' => 1], ['grupo_empresa_id' => 5, 'pessoa_id' => 3, 'created_by' => 1]]);

        $filed = fn (array $filter) => array_map(
            fn (string $nf) => str_contains(app(AccountingIntegrationFile::class)([...self::PERIOD, ...$filter])['file'], "NOTA FISCAL N. {$nf} "),
            ['NF-1', 'NF-2', 'NF-3'],
        );

        $this->assertSame([true, true, true], $filed([]));
        $this->assertSame([true, false, false], $filed(['pessoa_id' => 1]));
        $this->assertSame([false, true, true], $filed(['grupo_empresa_id' => 5]));
        $this->assertSame([false, true, false], $filed(['pessoa_id' => 2, 'grupo_empresa_id' => 5]));
    }

    public function test_a_ship_owner_order_with_a_payer_bank_goes_into_the_file_split_by_operation(): void
    {
        DB::table('cmn_banks')->insert([['id' => 1, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1], ['id' => 2, 'name' => 'Banco X', 'bank_number' => '999', 'created_by' => 1]]);
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'THC', 'ref_unity' => 1]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'Maersk & Cia']);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->booking(2, 'BKG-2', 'Cliente B', 'e');
        $this->expense(1, 1, ['ref_currency_br' => 1, 'billing' => 'c', 'buying_rate' => 230]);
        $this->expense(2, 2, ['ref_currency_br' => 1, 'billing' => 'p', 'buying_rate' => 70]);
        $this->order(7, 1, [1 => 230, 2 => 70], ['ref_banco' => 1]);
        $this->order(8, 1, [1 => 10], ['ref_banco' => 2]);

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $history = 'CUSTO COM TRANSPORTE REF RESERVA BKG-1 BKG-2 Maersk E Cia';
        $this->assertSame(implode("\r\n", [
            '|0000|07052088000134|',
            '|6000|V||||',
            "|6100|05/10/2026||1104|300,00||{$history}|||",
            "|6100|05/10/2026|2228||230,00||{$history}|||",
            "|6100|05/10/2026|2229||70,00||{$history}|||",
        ])."\r\n", $result['file']);
        $this->assertSame(1, $result['counts']['pagamento']);
        $this->assertSame(
            [['OP armador 8', 'Banco pagador sem conta contábil na Propar.', 'O banco Banco X não tem código no plano da Propar.']],
            array_map(fn (array $row) => [$row['documento'], $row['motivo'], $row['ajuste']], collect($result['rows'])->where('tipo', 'Pagamento')->values()->all()),
        );
    }

    public function test_only_bookings_whose_cost_cannot_be_found_are_issues(): void
    {
        DB::table('fin_expenses')->insert([['id' => 1, 'name' => 'THC', 'ref_unity' => 1], ['id' => 2, 'name' => 'Taxa Fiducia', 'ref_unity' => 1], ['id' => 3, 'name' => 'Frete', 'ref_unity' => 1]]);
        // Reserva 1 tem capa com custo: nada a ajustar.
        $this->invoicedBooking(1, 'i');
        $this->expense(1, 1, ['ref_currency_br' => 1, 'billing' => 'c']);
        DB::table('capa_processo')->insert(['capa_process_id' => 1, 'embarque_id' => 1, 'moeda_id' => 1]);
        DB::table('capa_processo_despesa_item')->insert(['capa_processo_id' => 1, 'fin_expenses_values_id' => 1, 'nome' => 'THC', 'valor' => 40]);
        // Reserva 2 sem capa: despesa em dólar com ordem ainda aberta bloqueia.
        $this->invoicedBooking(2, 'e');
        $this->expense(2, 2, ['ref_currency_br' => 2, 'billing' => 'p', 'ref_expense' => 3]);
        $this->order(9, 2, [2 => 30], ['status' => 0, 'payment_date' => null]);
        // Reserva 3 só tem FIDUCIA.
        $this->invoicedBooking(3, 'i');
        $this->expense(3, 3, ['ref_currency_br' => 1, 'billing' => 'c', 'ref_expense' => 2]);

        $rows = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->where('tipo', '!=', 'Emissão')->values();

        $this->assertSame([
            ['Apropriação', 'BKG-2', ['payment_order', 9], 'Ordem de pagamento 9 consta como Aberta, sem data de pagamento.'],
            ['Apropriação', 'BKG-3', ['booking', 3], 'Reserva sem despesas em R$ para apropriar.'],
        ], $rows->map(fn (array $row) => [$row['tipo'], $row['reserva'], $row['link'], $row['motivo']])->all());
    }

    /** @param  array{operation: string, expense: array<string, mixed>, incoterm?: int, counts: bool}  $case */
    #[DataProvider('mediatedExpenses')]
    public function test_only_an_expense_that_dmf_charges_or_pays_is_part_of_the_cost(array $case): void
    {
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'Frete', 'ref_unity' => 1]);
        $this->invoicedBooking(1, $case['operation']);
        DB::table('embarque')->where('embarque_id', 1)->update(['incoterm_id' => $case['incoterm'] ?? null]);
        $this->expense(1, 1, ['ref_currency_br' => 2, ...$case['expense']]);

        $issue = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->firstWhere('tipo', 'Apropriação');

        $this->assertSame($case['counts'] ? 'Não há ordem de pagamento associada à despesa Frete.' : 'Reserva sem despesas em R$ para apropriar.', $issue['motivo']);
    }

    /** @return array<string, array{0: array{operation: string, expense: array<string, mixed>, incoterm?: int, counts: bool}}> */
    public static function mediatedExpenses(): array
    {
        return [
            'importação collect' => [['operation' => 'i', 'expense' => ['billing' => 'c'], 'counts' => true]],
            'importação prepaid' => [['operation' => 'i', 'expense' => ['billing' => 'p'], 'counts' => false]],
            'exportação collect' => [['operation' => 'e', 'expense' => ['billing' => 'c'], 'counts' => false]],
            'exportação EXW' => [['operation' => 'e', 'expense' => ['billing' => 'c'], 'incoterm' => 1, 'counts' => true]],
            'outros, importação collect' => [['operation' => 'i', 'expense' => ['billing' => 'c', 'ref_due_to' => 2], 'counts' => true]],
            'due to fora das ordens' => [['operation' => 'i', 'expense' => ['billing' => 'c', 'ref_due_to' => 1], 'counts' => false]],
            'due to DMF' => [['operation' => 'i', 'expense' => ['billing' => 'c', 'ref_due_to' => 7], 'counts' => false]],
            'custo zero' => [['operation' => 'i', 'expense' => ['billing' => 'c', 'buying_rate' => 0.001], 'counts' => false]],
        ];
    }

    public function test_an_expense_switched_off_in_every_order_is_ignored(): void
    {
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'Frete', 'ref_unity' => 1]);
        // Reserva 1: desligada na ordem do armador. Reserva 2: desligada na ordem outros. Reserva 3: desligada numa, ligada noutra.
        foreach ([1, 2, 3] as $id) {
            $this->invoicedBooking($id, 'i');
            $this->expense($id, $id, ['ref_currency_br' => 2, 'billing' => 'c', 'ref_due_to' => $id === 2 ? 2 : 3]);
        }
        $this->order(7, 1, [1 => 30, 3 => 30], ['status' => 0, 'payment_date' => null]);
        DB::table('fin_payment_order_items_disabled')->insert([
            ['ref_fin_payment_order' => 7, 'ref_expense' => 1, 'status' => 0, 'created_by' => 1, 'created_at' => '2026-10-05'],
            ['ref_fin_payment_order' => 7, 'ref_expense' => 3, 'status' => 0, 'created_by' => 1, 'created_at' => '2026-10-05'],
        ]);
        $this->order(8, 1, [3 => 30], ['status' => 0, 'payment_date' => null]);
        DB::table('ordem_pagamento_item')->insert(['ordem_pagamento_id' => 5, 'ref_expense' => 2, 'ref_currency' => 2, 'item_value' => 30, 'status' => 0, 'created_at' => '2026-10-05']);
        DB::table('ordem_pagamento')->insert(['ordem_pagamento_id' => 5, 'status' => 0, 'created_at' => '2026-10-05', 'ref_type' => 1, 'ref_embarque' => 2]);

        $rows = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->where('tipo', 'Apropriação')->values();

        $this->assertSame([['BKG-3', 'Ordem de pagamento 8 consta como Aberta, sem data de pagamento.']], $rows->map(fn (array $row) => [$row['reserva'], $row['motivo']])->all());
    }

    public function test_a_foreign_currency_expense_without_a_paid_value_in_reais_blocks_the_acquisition(): void
    {
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'Frete', 'ref_unity' => 1]);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->charge(1, 1, ['total_value' => 10, 'status' => 0], '2026-10-10', null, 'NF-1');
        DB::table('fin_expenses_values')->insert(['id' => 1, 'ref_expense' => 1, 'ref_embarque' => 1, 'buying_rate' => 5, 'ref_currency_br' => 2, 'ref_due_to' => 3, 'billing' => 'c']);
        $this->order(9, 1, [1 => 0], ['status' => 0, 'payment_date' => null]);

        $issue = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->firstWhere('tipo', 'Apropriação');

        $this->assertSame(['Despesa Frete em moeda estrangeira sem valor em R$ na ordem de pagamento.', 'Na ordem de pagamento, informar o valor em R$ desta despesa.', 'NF NF-1', ['booking', 1]], [$issue['motivo'], $issue['ajuste'], $issue['documento'], $issue['link']]);
    }

    public function test_the_writer_cleans_the_history_and_skips_batches_without_two_legs(): void
    {
        $writer = new IntegrationFileWriter;
        $leg = fn (string $debit, string $credit, float $value) => ['data' => '2026-10-10', 'debito' => $debit, 'credito' => $credit, 'valor' => $value, 'historico' => "Ação & Cia|1º nº 2\r\n  C (x)_y"];

        $this->assertSame('|6100|10/10/2026|1||5,00||Acao E Cia 1 N. 2 C x y|||', $writer->line($leg('1', '', 5)));
        $this->assertSame('', $writer->line($leg('', '', 5)));
        $this->assertSame('', $writer->render([[$leg('1', '', 5)]]));
        $this->assertFalse($writer->balanced([$leg('1', '', 5), $leg('', '2', 4)]));
        $this->assertSame('1102', IntegrationAccounts::bank('Banco Sicredi S.A.', '0'));
        $this->assertSame('1100', IntegrationAccounts::bank('', '001'));
    }

    private function invoicedBooking(int $id, string $operation): void
    {
        $this->booking($id, "BKG-{$id}", "Cliente {$id}", $operation);
        $this->charge($id, $id, ['total_value' => 10, 'status' => 0], '2026-10-10', null, "NF-{$id}");
    }

    /** Despesa de compra da reserva, por padrão com due to armador. */
    private function expense(int $id, int $booking, array $attributes): void
    {
        DB::table('fin_expenses_values')->insert(['id' => $id, 'ref_embarque' => $booking, 'ref_expense' => 1, 'buying_rate' => 100, 'ref_due_to' => 3, ...$attributes]);
    }

    /** @param  array<int, float>  $items  despesa => valor em R$ */
    private function order(int $id, int $booking, array $items, array $attributes = []): void
    {
        DB::table('fin_payment_orders')->insert(['id' => $id, 'ref_armador' => 1, 'ref_type' => 1, 'ref_embarque' => $booking, 'status' => 1, 'payment_date' => '2026-10-05', 'created_at' => '2026-10-05', ...$attributes]);

        foreach ($items as $expense => $value) {
            DB::table('fin_payment_order_items')->insert(['ref_payment_order' => $id, 'ref_expense' => $expense, 'ref_currency' => 1, 'item_value' => $value, 'ref_bl' => 0, 'created_at' => '2026-10-05']);
        }
    }

    private function booking(int $id, string $booking, string $client, string $operation, int $qtdBl = 1, ?int $clientId = null): void
    {
        DB::table('pessoa')->insertOrIgnore(['pessoa_id' => $clientId ?? $id, 'nome' => $client]);
        DB::table('embarque')->insert(['embarque_id' => $id, 'booking' => $booking, 'cliente_id' => $clientId ?? $id, 'qtd_bl' => $qtdBl, 'impor_expor' => $operation]);
    }

    /** NFS-e autorizada da cobrança, com a emissão no payload. */
    private function charge(int $id, int $booking, array $charge, string $issued, ?string $key = null, ?string $number = null): void
    {
        DB::table('fin_charges')->insert(['id' => $id, 'ref_type' => 1, 'ref_booking' => $booking, 'created_at' => '2026-10-01', 'num_nota_fiscal' => $number, ...$charge]);
        DB::table('fin_charges_nfse')->insert([
            'ref_charge' => $id, 'id_externo' => "ext-{$id}", 'status' => 'autorizada', 'chave_acesso' => $key,
            'payload_json' => json_encode(['data_emissao' => $issued]), 'created_at' => $issued.' 10:00:00',
        ]);
    }

    private function key(string $number): string
    {
        return str_repeat('1', 23).str_pad($number, 13, '0', STR_PAD_LEFT).str_repeat('1', 14);
    }
}
