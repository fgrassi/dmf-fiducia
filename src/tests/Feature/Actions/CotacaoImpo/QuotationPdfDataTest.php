<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\QuotationPdfData;
use App\Models\CotacaoImpo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationPdfDataTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private const PER_BL = 1;

    private const PER_CONTAINER = 2;

    private const WEIGHT_MEASURE = 3;

    private const LCL = QuotationPdfData::LCL_EQUIPMENT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('tipo_container')->insert(['tipo_container_id' => self::LCL, 'nome' => 'LCL', 'tipo_embarque' => 'm']);
    }

    #[TestWith([30, '10,00', '50,00', 50.0])]
    #[TestWith([80, '80,00', '80,00', 80.0])]
    public function test_lcl_origin_charges_the_weight_measure_expense_by_the_factor_or_by_its_minimum(float $minimum, string $sale, string $total, float $sum): void
    {
        $quotation = $this->lclQuotation();
        $this->item($quotation, $this->charge('Handling', self::WEIGHT_MEASURE), ['origem' => 1, 'valor_venda' => 10, 'venda_minimo' => $minimum]);

        $data = $this->data($quotation);
        $cell = $data['origin'][0]['cells'][self::LCL];

        $this->assertSame(['USD '.$sale, 'USD '.$total, 'USD '.number_format($minimum, 2, ',', '.')], [$cell['sale'], $cell['total'], $cell['minimum']]);
        $this->assertSame(['USD' => $sum], $data['subtotals']);
    }

    public function test_lcl_destination_below_the_minimum_keeps_the_unit_value_and_totals_the_minimum(): void
    {
        $quotation = $this->lclQuotation();
        $this->item($quotation, $this->charge('THC', self::WEIGHT_MEASURE), ['valor_venda' => 10, 'venda_minimo' => 80]);

        $cell = $this->data($quotation)['destination'][0]['cells'][self::LCL];

        $this->assertSame(['USD 10,00', 'USD 80,00', 'USD 80,00'], [$cell['sale'], $cell['total'], $cell['minimum']]);
    }

    public function test_shows_only_the_currency_for_an_expense_without_value(): void
    {
        $quotation = $this->fclQuotation();
        $this->item($quotation, $this->charge('Courier'), ['valor_venda' => null]);

        $this->assertSame('USD ', $this->data($quotation)['destination'][0]['cells'][$this->equipment]['sale']);
    }

    #[TestWith([1, '10,00'])]
    #[TestWith([0, '20,00'])]
    public function test_a_repeated_expense_shows_the_first_row_at_origin_and_the_last_at_destination(int $origin, string $shown): void
    {
        $quotation = $this->fclQuotation();
        $expense = $this->charge('THC');
        $this->item($quotation, $expense, ['origem' => $origin, 'valor_venda' => 10]);
        $this->item($quotation, $expense, ['origem' => $origin, 'valor_venda' => 20]);

        $data = $this->data($quotation);

        $this->assertSame('USD '.$shown, $data[$origin ? 'origin' : 'destination'][0]['cells'][$this->equipment]['sale']);
    }

    public function test_hidden_and_all_in_expenses_are_not_listed_and_the_all_in_ones_are_named(): void
    {
        $quotation = $this->fclQuotation();
        $this->item($quotation, $this->charge('ISPS'));
        $this->item($quotation, $this->charge('Oculta'), ['oculta' => 1]);
        $this->item($quotation, $this->charge('BAF'), ['all_in' => 1]);

        $data = $this->data($quotation);

        $this->assertSame(['ISPS'], array_column($data['destination'], 'label'));
        $this->assertSame('BAF', $data['all_in']);
    }

    public function test_full_totals_multiply_by_the_containers_and_count_a_per_bl_expense_once(): void
    {
        $quotation = $this->fclQuotation(quantity: 3, attributes: ['qtd_bl' => 2]);
        $second = $this->addContainer($quotation, '20 DRY', 2);
        $perBl = $this->charge('BL', self::PER_BL);
        $this->item($quotation, $this->charge('THC'), ['valor_venda' => 100]);
        $this->item($quotation, $this->charge('ISPS'), ['valor_venda' => 10, 'tipo_container_id' => $second, 'moeda_venda_id' => self::BRL]);
        $this->item($quotation, $perBl, ['valor_venda' => 50, 'tipo_container_id' => null]);

        $data = $this->data($quotation);

        // THC: 100 × 3 = 300; BL: 50 × 2 BLs = 100, uma vez só; ISPS: 10 × 2 = 20.
        $this->assertSame(['USD' => 400.0, 'R$' => 20.0], [...['USD' => $data['totals']['USD']], 'R$' => $data['totals']['R$']]);
    }

    public function test_full_freight_and_fuel_enter_the_totals_once_per_equipment(): void
    {
        $quotation = $this->fclQuotation(quantity: 2);
        $freight = $this->ruled('Ocean Freight', 'OCEAN FREIGHT', self::PER_CONTAINER);
        $surcharge = $this->ruled('Ocean Freight', 'GRI', self::PER_CONTAINER);
        $fuel = $this->ruled('COMBUSTIVEL', 'BUNKER', self::PER_CONTAINER);
        $this->item($quotation, $freight, ['valor_venda' => 1000]);
        $this->item($quotation, $surcharge, ['valor_venda' => 200]);
        $this->item($quotation, $fuel, ['valor_venda' => 50]);

        $data = $this->data($quotation);

        $this->assertSame([['OCEAN FREIGHT', 'GRI'], 'USD 1.200,00', 'USD 50,00'], [
            $data['freight']['names'], $data['freight']['values'][$this->equipment]['unit'], $data['fuel']['values'][$this->equipment]['accumulated'],
        ]);
        $this->assertSame(['USD' => 2500.0], $data['totals']);
        $this->assertSame([], $data['destination']);
    }

    public function test_lcl_freight_totals_only_the_weight_measure_rows_and_subtotals_everything(): void
    {
        $quotation = $this->lclQuotation();
        $this->item($quotation, $this->ruled('Ocean Freight', 'OCEAN FREIGHT', self::WEIGHT_MEASURE), ['valor_venda' => 40, 'venda_minimo' => 50]);
        $this->item($quotation, $this->ruled('Ocean Freight', 'GRI', self::PER_BL), ['valor_venda' => 15]);

        $data = $this->data($quotation);
        $freight = $data['freight']['values'][self::LCL];

        // W/M: 40 × 5 = 200, acima do mínimo; o GRI não entra no "Valor Total".
        $this->assertSame(['USD 55,00', 'USD 200,00', 'USD 50,00'], [$freight['unit'], $freight['total'], $freight['minimum']]);
        $this->assertSame(['USD' => 215.0], $data['subtotals']);
    }

    public function test_a_quotation_without_freight_opens_no_row_without_currency(): void
    {
        $quotation = $this->fclQuotation();
        $this->item($quotation, $this->charge('THC'), ['valor_venda' => 100]);

        $this->assertSame(['USD' => 100.0], $this->data($quotation)['totals']);
    }

    public function test_lcl_ows_has_its_own_block_and_enters_the_subtotals(): void
    {
        $quotation = $this->lclQuotation();
        $this->item($quotation, $this->charge('OWS', self::WEIGHT_MEASURE, 26), ['valor_venda' => 10, 'venda_minimo' => 30]);

        $data = $this->data($quotation);

        $this->assertSame(['USD 10,00', 'USD 50,00', 'USD 30,00'], [$data['ows'][0]['unit'], $data['ows'][0]['total'], $data['ows'][0]['minimum']]);
        $this->assertSame([[], ['USD' => 50.0]], [$data['destination'], $data['subtotals']]);
    }

    public function test_has_no_ows_block_when_every_ows_expense_is_hidden(): void
    {
        $quotation = $this->fclQuotation();
        $this->item($quotation, $this->charge('OWS', id: 26), ['oculta' => 1]);

        $this->assertSame([], $this->data($quotation)['ows']);
    }

    public function test_iof_covers_the_marked_foreign_expenses_even_hidden_and_is_added_to_the_totals(): void
    {
        $quotation = $this->fclQuotation(quantity: 2, attributes: ['mostra_somatorio_iof' => 's']);
        $this->item($quotation, $this->charge('THC'), ['valor_venda' => 1000, 'iof' => 1]);
        $this->item($quotation, $this->charge('Oculta'), ['valor_venda' => 100, 'iof' => 1, 'oculta' => 1]);
        $this->item($quotation, $this->charge('Nacional'), ['valor_venda' => 500, 'iof' => 1, 'moeda_venda_id' => self::BRL]);
        $this->item($quotation, $this->charge('Desmarcada'), ['valor_venda' => 700, 'iof' => 0]);
        $this->item($quotation, $this->charge('BL Fee', id: 11), ['valor_venda' => 300, 'iof' => 1]);
        $exempt = $this->charge('Isenta');
        DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => 10, 'despesa_id' => $exempt]);
        $this->item($quotation, $exempt, ['valor_venda' => 900, 'iof' => 1]);

        $data = $this->data($quotation);

        // IOF: (1000 + 100) × 2 containers × 3,5% = 77. Somatório visível: (1000 + 500/R$ + 700 + 300 + 900) × 2.
        $this->assertEqualsWithDelta(77.0, $data['iof']['USD'], 0.0001);
        $this->assertEqualsWithDelta(5877.0, $data['totals']['USD'], 0.0001);
        $this->assertSame(1000.0, $data['totals']['R$']);
    }

    public function test_hides_the_sums_and_the_iof_when_the_quotation_turns_them_off(): void
    {
        $quotation = $this->lclQuotation(['mostra_somatorio' => 'n', 'mostra_somatorio_iof' => 'n']);
        $this->item($quotation, $this->charge('THC'), ['valor_venda' => 100, 'iof' => 1]);

        $data = $this->data($quotation);

        $this->assertSame([[], [], []], [$data['subtotals'], $data['iof'], $data['totals']]);
    }

    public function test_rounds_half_cents_like_the_legacy_php(): void
    {
        $this->assertSame('1.311,26', QuotationPdfData::number(1311.255));
    }

    /** @return array<string, mixed> */
    private function data(CotacaoImpo $quotation): array
    {
        return app(QuotationPdfData::class)($quotation);
    }

    /**
     * Cotação fracionada com fator 5 (o maior entre peso e volume).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function lclQuotation(array $attributes = []): CotacaoImpo
    {
        $this->equipment = self::LCL;

        return $this->withSums($attributes + ['peso' => 2, 'volume' => 5], 1);
    }

    /** @param  array<string, mixed>  $attributes */
    private function fclQuotation(int $quantity = 1, array $attributes = []): CotacaoImpo
    {
        return $this->withSums($attributes, $quantity);
    }

    /** @param  array<string, mixed>  $attributes */
    private function withSums(array $attributes, int $quantity): CotacaoImpo
    {
        $quotation = $this->quotation();
        $quotation->update($attributes + ['mostra_somatorio' => 's', 'mostra_somatorio_iof' => 'n']);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => $quantity]);

        return $quotation;
    }

    private function addContainer(CotacaoImpo $quotation, string $name, int $quantity): int
    {
        $type = DB::table('tipo_container')->insertGetId(['nome' => $name, 'tipo_embarque' => 'm']);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $type, 'quantidade' => $quantity]);

        return $type;
    }

    private function charge(string $name, int $unity = self::PER_CONTAINER, ?int $id = null): int
    {
        return DB::table('fin_expenses')->insertGetId(['id' => $id ?? 5000 + DB::table('fin_expenses')->count(), 'name' => $name, 'ref_unity' => $unity]);
    }

    private function ruled(string $rule, string $name, int $unity): int
    {
        $expense = $this->charge($name, $unity);
        $id = DB::table('regra_despesa_cobranca')->where('nome', $rule)->value('regra_despesa_cobranca_id')
            ?? DB::table('regra_despesa_cobranca')->insertGetId(['nome' => $rule, 'tipo_embarque' => 'm', 'impor_expor' => 'i']);
        DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => $id, 'despesa_id' => $expense]);

        return $expense;
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(CotacaoImpo $quotation, int $expense, array $attributes = []): void
    {
        DB::table('cotacao_impo_item')->insert($attributes + [
            'cotacao_impo_id' => $quotation->getKey(), 'despesa_id' => $expense, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD,
            'tipo_container_id' => $this->equipment, 'valor_venda' => 100, 'origem' => 0, 'iof' => 0,
        ]);
    }
}
