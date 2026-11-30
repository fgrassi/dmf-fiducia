<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\ImportMatrixValues;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ImportMatrixValuesTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
    }

    public function test_takes_the_carrier_line_that_starts_last_even_before_it_starts(): void
    {
        $thc = $this->expense();
        $this->carrierMatrix($thc, ['due_from' => '2026-01-01', 'expense_value' => 100]);
        $future = $this->carrierMatrix($thc, ['due_from' => '2026-12-01', 'expense_value' => 150, 'compra_minimo' => 20, 'venda_minimo' => 30]);

        $this->assertSame(
            [['valor_compra' => 150.0, 'compra_minimo' => 20.0, 'venda_minimo' => 30.0, 'due_from' => '2026-12-01', 'fin_expenses_matrix_id' => $future, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => null, 'origem' => '0']],
            $this->items($this->import(), 'valor_compra', 'compra_minimo', 'venda_minimo', 'due_from', 'fin_expenses_matrix_id', 'moeda_compra_id', 'moeda_venda_id', 'origem'),
        );
    }

    public function test_ignores_carrier_lines_that_ended_or_belong_to_another_origin_country_port_or_equipment(): void
    {
        $ended = $this->expense('ENDS TODAY');
        $this->carrierMatrix($ended, ['due_to' => '2026-11-18']);
        $country = $this->expense('COUNTRY');
        $this->carrierMatrix($country, ['due_from' => '2026-01-01', 'expense_value' => 10]);
        $this->carrierMatrix($country, ['due_from' => '2026-02-01', 'expense_value' => 20, 'pais_origem_id' => 99]);
        $this->carrierMatrix($this->expense('OTHER EQUIPMENT'), ['ref_equipamento' => 9999]);
        $this->carrierMatrix($this->expense('EXPORT'), ['type' => 'e']);
        $this->carrierMatrix($this->expense('OTHER PORT'), ['ref_armador_porto' => DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $this->origin])]);
        $sameCountry = $this->expense('SAME COUNTRY');
        $this->carrierMatrix($sameCountry, ['pais_origem_id' => 10, 'expense_value' => 40]);

        $this->assertSame(
            [['despesa_id' => $country, 'valor_compra' => 10.0], ['despesa_id' => $sameCountry, 'valor_compra' => 40.0]],
            $this->items($this->import(), 'despesa_id', 'valor_compra'),
        );
    }

    #[TestWith([1, 180, 180.0])]
    #[TestWith([1, 0, 100.0])]
    #[TestWith([0, 180, 100.0])]
    public function test_a_dangerous_cargo_equipment_uses_the_imo_value_when_there_is_one(int $flag, int $imoValue, float $expected): void
    {
        $this->carrierMatrix($this->expense(), ['imo_value' => $imoValue]);
        $quotation = $this->quotation();
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 1, 'flag_imo' => $flag]);

        app(ImportMatrixValues::class)($quotation, $this->equipment);

        $this->assertSame([['valor_compra' => $expected]], $this->items($quotation, 'valor_compra'));
    }

    public function test_the_client_line_replaces_the_carrier_values_and_keeps_the_rest_of_the_item(): void
    {
        $thc = $this->expense();
        $line = $this->carrierMatrix($thc, ['venda_minimo' => 30]);
        $this->personMatrix($this->client, $thc, ['expense_value' => 250, 'ref_currency' => self::BRL]);
        $this->personMatrix($this->client, $thc, ['billing' => 'p', 'valor_compra' => 80, 'moeda_compra_id' => self::USD]);

        $this->assertSame(
            [
                ['tipo_cobranca' => 'c', 'moeda_compra_id' => self::BRL, 'valor_compra' => null, 'moeda_venda_id' => self::BRL, 'valor_venda' => 250.0, 'venda_minimo' => 30.0, 'fin_expenses_matrix_id' => $line],
                ['tipo_cobranca' => 'p', 'moeda_compra_id' => self::USD, 'valor_compra' => 80.0, 'moeda_venda_id' => self::USD, 'valor_venda' => 200.0, 'venda_minimo' => null, 'fin_expenses_matrix_id' => null],
            ],
            $this->items($this->import(), 'tipo_cobranca', 'moeda_compra_id', 'valor_compra', 'moeda_venda_id', 'valor_venda', 'venda_minimo', 'fin_expenses_matrix_id'),
        );
    }

    public function test_client_lines_must_be_current_for_import_and_for_the_destination_port(): void
    {
        $lastDay = $this->expense('LAST DAY');
        $this->personMatrix($this->client, $lastDay, ['due_to' => '2026-11-18', 'porto_id' => $this->destination, 'impor_expor' => 'b']);
        $this->personMatrix($this->client, $this->expense('ENDED'), ['due_to' => '2026-11-17']);
        $this->personMatrix($this->client, $this->expense('NOT STARTED'), ['due_from' => '2026-11-19']);
        $this->personMatrix($this->client, $this->expense('EXPORT EXPENSE', 'e'));
        $this->personMatrix($this->client, $this->expense('EXPORT LINE'), ['impor_expor' => 'e']);
        $this->personMatrix($this->client, $this->expense('OTHER PORT'), ['porto_id' => $this->origin]);

        $this->assertSame([['despesa_id' => $lastDay]], $this->items($this->import(), 'despesa_id'));
    }

    public function test_agent_lines_bring_only_the_cost_whatever_their_port_and_booking_type(): void
    {
        $thc = $this->expense();
        $this->personMatrix($this->agent, $thc, ['porto_id' => $this->origin, 'impor_expor' => 'e', 'valor_compra' => 999]);

        $this->assertSame(
            [['despesa_id' => $thc, 'valor_compra' => 200.0, 'moeda_compra_id' => self::USD, 'valor_venda' => null]],
            $this->items($this->import(), 'despesa_id', 'valor_compra', 'moeda_compra_id', 'valor_venda'),
        );
    }

    public function test_leaves_out_broker_expenses_that_an_open_ended_client_line_covers(): void
    {
        $open = $this->expense('OPEN');
        $this->brokerMatrix($open);
        $this->personMatrix($this->client, $open, ['billing' => 'p']);
        $dated = $this->expense('DATED');
        $this->brokerMatrix($dated);
        $this->personMatrix($this->client, $dated, ['billing' => 'p', 'due_to' => '2026-12-31']);

        $this->assertSame(
            [
                ['despesa_id' => $open, 'tipo_cobranca' => 'p'],
                ['despesa_id' => $dated, 'tipo_cobranca' => 'c'],
                ['despesa_id' => $dated, 'tipo_cobranca' => 'p'],
            ],
            $this->items($this->import(), 'despesa_id', 'tipo_cobranca'),
        );
    }

    #[TestWith([self::USD, null, 1])]
    #[TestWith([self::BRL, null, 0])]
    #[TestWith([self::BRL, self::USD, 1])]
    #[TestWith([self::USD, self::BRL, 0])]
    public function test_a_new_item_pays_iof_by_the_sale_currency_or_by_the_cost_currency_without_a_sale(int $cost, ?int $sale, int $expected): void
    {
        $thc = $this->expense();
        $sale === null
            ? $this->carrierMatrix($thc, ['ref_currency' => $cost])
            : $this->personMatrix($this->client, $thc, ['ref_currency' => $sale, 'moeda_compra_id' => $cost, 'valor_compra' => 1]);

        $this->assertSame([['iof' => $expected]], $this->items($this->import(), 'iof'));
    }

    public function test_bl_fee_and_the_expenses_of_the_exempt_rule_never_pay_iof(): void
    {
        $blFee = DB::table('fin_expenses')->insertGetId(['id' => 951, 'name' => 'BL FEE', 'ref_currency' => self::USD, 'ref_unity' => 1, 'operation_type' => 'i']);
        $exempt = $this->expense('ISENTA');
        DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => 10, 'despesa_id' => $exempt]);
        $this->carrierMatrix($blFee);
        $this->carrierMatrix($exempt);

        $this->assertSame([['iof' => 0], ['iof' => 0]], $this->items($this->import(), 'iof'));
    }

    public function test_importing_again_updates_the_item_and_keeps_the_iof_marked_by_hand(): void
    {
        $this->carrierMatrix($this->expense());
        $quotation = $this->import();
        CotacaoImpoItem::query()->update(['iof' => 0, 'valor_compra' => 1, 'origem' => '1']);

        app(ImportMatrixValues::class)($quotation, $this->equipment);

        $this->assertSame([['valor_compra' => 100.0, 'iof' => 0, 'origem' => '0']], $this->items($quotation, 'valor_compra', 'iof', 'origem'));
    }

    private function import(): CotacaoImpo
    {
        $quotation = $this->quotation();
        app(ImportMatrixValues::class)($quotation, $this->equipment);

        return $quotation;
    }
}
