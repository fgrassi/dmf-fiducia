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

    public function test_lcl_ows_has_its_own_block_and_enters_the_subtotals(): void
    {
        $quotation = $this->lclQuotation();
        $this->item($quotation, $this->charge('OWS', self::WEIGHT_MEASURE, 26), ['valor_venda' => 10, 'venda_minimo' => 30]);

        $data = $this->data($quotation);

        $this->assertSame(['USD 10,00', 'USD 50,00', 'USD 30,00'], [$data['ows'][0]['unit'], $data['ows'][0]['total'], $data['ows'][0]['minimum']]);
        $this->assertSame([[], ['USD' => 50.0]], [$data['destination'], $data['subtotals']]);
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
