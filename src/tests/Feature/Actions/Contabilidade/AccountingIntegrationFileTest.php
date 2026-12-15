<?php

namespace Tests\Feature\Actions\Contabilidade;

use App\Actions\Contabilidade\AccountingIntegrationFile;
use App\Actions\Contabilidade\IntegrationAccounts;
use App\Actions\Contabilidade\IntegrationFileWriter;
use DomainException;
use Illuminate\Support\Facades\DB;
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
            '|6100|10/10/2026|2018||900,00||NOTA FISCAL Nº 123 Cliente A|||',
            '|6100|10/10/2026||2226|900,00||NOTA FISCAL Nº 123 Cliente A|||',
            '|6000|V||||',
            '|6100|20/10/2026|1104||900,00||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 NF Nº 123|||',
            '|6100|20/10/2026||2018|900,00||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 NF Nº 123|||',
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
        $this->assertStringContainsString('|6100|20/10/2026|1102||150,50||RECEBIMENTO DE Cliente A REF RESERVA BKG-1 BKG-2 NF Nº NF-1 NF-2|||', $result['file']);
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

    public function test_payment_orders_are_issues_with_the_exchange_variation_over_the_principal(): void
    {
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'THC', 'ref_unity' => 1]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'Maersk']);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i', qtdBl: 2);
        DB::table('fin_expenses_values')->insert(['id' => 1, 'ref_expense' => 1, 'ref_embarque' => 1, 'buying_rate' => 100, 'ref_currency_br' => 1]);
        DB::table('fin_payment_orders')->insert(['id' => 7, 'ref_armador' => 1, 'ref_type' => 1, 'ref_embarque' => 1, 'status' => 1, 'payment_date' => '2026-10-05', 'created_at' => '2026-10-05']);
        DB::table('fin_payment_order_items')->insert(['ref_payment_order' => 7, 'ref_expense' => 1, 'ref_currency' => 1, 'item_value' => 230, 'ref_bl' => 0, 'created_at' => '2026-10-05']);

        $result = app(AccountingIntegrationFile::class)(self::PERIOD);

        $this->assertSame('', $result['file']);
        $this->assertSame([
            ['Pagamento', 'OP armador 7', 'Maersk', 'BKG-1', 230.0, ['payment_order', 7]],
            ['Variação cambial', 'OP armador 7', 'Maersk', 'BKG-1', 30.0, ['payment_order', 7]],
        ], array_map(fn (array $row) => [$row['tipo'], $row['documento'], $row['cliente'], $row['reserva'], $row['valor'], $row['link']], $result['rows']));
    }

    public function test_the_acquisition_of_a_booking_comes_from_the_cover_or_the_expenses_and_ignores_fiducia(): void
    {
        DB::table('fin_expenses')->insert([['id' => 1, 'name' => 'THC', 'ref_unity' => 1], ['id' => 2, 'name' => 'Taxa Fiducia', 'ref_unity' => 1], ['id' => 3, 'name' => 'Frete', 'ref_unity' => 1]]);
        // Reserva 1 tem capa: vale a capa, sem a FIDUCIA.
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->charge(1, 1, ['total_value' => 10, 'status' => 0], '2026-10-10', null, 'NF-1');
        DB::table('capa_processo')->insert(['capa_process_id' => 1, 'embarque_id' => 1, 'moeda_id' => 1]);
        DB::table('capa_processo_despesa_item')->insert([['capa_processo_id' => 1, 'fin_expenses_values_id' => 1, 'nome' => 'THC', 'valor' => 40], ['capa_processo_id' => 1, 'fin_expenses_values_id' => 2, 'nome' => 'FIDUCIA', 'valor' => 99]]);
        // Reserva 2 sem capa: despesa em R$ (20) + despesa em dólar com ordem ainda aberta bloqueia.
        $this->booking(2, 'BKG-2', 'Cliente B', 'e');
        $this->charge(2, 2, ['total_value' => 10, 'status' => 0], '2026-10-11', null, 'NF-2');
        DB::table('fin_expenses_values')->insert([
            ['id' => 1, 'ref_expense' => 1, 'ref_embarque' => 2, 'buying_rate' => 20, 'ref_currency_br' => 1],
            ['id' => 2, 'ref_expense' => 3, 'ref_embarque' => 2, 'buying_rate' => 5, 'ref_currency_br' => 2],
        ]);
        DB::table('fin_payment_orders')->insert(['id' => 9, 'ref_armador' => 1, 'ref_type' => 1, 'ref_embarque' => 2, 'status' => 0, 'created_at' => '2026-10-05']);
        DB::table('fin_payment_order_items')->insert(['ref_payment_order' => 9, 'ref_expense' => 2, 'ref_currency' => 2, 'item_value' => 30, 'ref_bl' => 0, 'created_at' => '2026-10-05']);
        // Reserva 3 sem nenhuma despesa.
        $this->booking(3, 'BKG-3', 'Cliente C', 'i');
        $this->charge(3, 3, ['total_value' => 10, 'status' => 0], '2026-10-12', null, 'NF-3');

        $rows = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->where('tipo', '!=', 'Emissão')->values();

        $this->assertSame([
            ['Apropriação', 'BKG-2', 0.0, ['payment_order', 9], 'Ordem de pagamento 9 consta como Aberta, sem data de pagamento.'],
            ['Apropriação', 'BKG-3', 0.0, ['booking', 3], 'Reserva sem despesas em R$ para apropriar.'],
            ['Aquisição', 'BKG-1', 40.0, ['booking', 1], 'A conta 2239 foi eliminada. O custo entra na aquisição da capa, com crédito no fornecedor ou no banco.'],
        ], $rows->map(fn (array $row) => [$row['tipo'], $row['reserva'], $row['valor'], $row['link'], $row['motivo']])->all());
    }

    public function test_a_foreign_currency_expense_without_a_paid_value_in_reais_blocks_the_acquisition(): void
    {
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'Frete', 'ref_unity' => 1]);
        $this->booking(1, 'BKG-1', 'Cliente A', 'i');
        $this->charge(1, 1, ['total_value' => 10, 'status' => 0], '2026-10-10', null, 'NF-1');
        DB::table('fin_expenses_values')->insert(['id' => 1, 'ref_expense' => 1, 'ref_embarque' => 1, 'buying_rate' => 5, 'ref_currency_br' => 2]);

        $issue = collect(app(AccountingIntegrationFile::class)(self::PERIOD)['rows'])->firstWhere('tipo', 'Apropriação');

        $this->assertSame(['Despesa Frete em moeda estrangeira sem valor em R$ na ordem de pagamento.', 'Na ordem de pagamento, informar o valor em R$ desta despesa.', 'NF NF-1', ['booking', 1]], [$issue['motivo'], $issue['ajuste'], $issue['documento'], $issue['link']]);
    }

    public function test_the_writer_cleans_the_history_and_skips_batches_without_two_legs(): void
    {
        $writer = new IntegrationFileWriter;
        $leg = fn (string $debit, string $credit, float $value) => ['data' => '2026-10-10', 'debito' => $debit, 'credito' => $credit, 'valor' => $value, 'historico' => "A|B\r\n  C"];

        $this->assertSame('|6100|10/10/2026|1||5,00||A B C|||', $writer->line($leg('1', '', 5)));
        $this->assertSame('', $writer->line($leg('', '', 5)));
        $this->assertSame('', $writer->render([[$leg('1', '', 5)]]));
        $this->assertFalse($writer->balanced([$leg('1', '', 5), $leg('', '2', 4)]));
        $this->assertSame('1102', IntegrationAccounts::bank('Banco Sicredi S.A.', '0'));
        $this->assertSame('1100', IntegrationAccounts::bank('', '001'));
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
