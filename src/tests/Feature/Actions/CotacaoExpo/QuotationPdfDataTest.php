<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\QuotationPdfData;
use App\Models\CotacaoExpo;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationPdfDataTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private const LCL = 20;

    private const WM = 3;

    private int $quotation;

    private int $freight;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('fin_expenses_unities')->insert([['id' => 2, 'name' => 'Container', 'acronym' => 'CTR'], ['id' => self::WM, 'name' => 'W/M', 'acronym' => 'WM']]);
        DB::table('tipo_container')->insert(['tipo_container_id' => self::LCL, 'nome' => 'LCL', 'tipo_embarque' => 'm']);
        $this->quotation = DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'armador_id' => $this->carrier, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination,
            'transit_time' => 30, 'validade' => '2026-12-31', 'status' => CotacaoExpo::CREATED, 'created_at' => '2026-11-01 10:00:00',
        ]);
        $this->freight = $this->expense('OCEAN FREIGHT');
        $rule = DB::table('regra_despesa_cobranca')->insertGetId(['nome' => 'Ocean Freight', 'tipo_embarque' => 'm', 'impor_expor' => 'e']);
        DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => $rule, 'despesa_id' => $this->freight]);
    }

    public function test_full_container_quotation_shows_a_value_per_equipment(): void
    {
        $twenty = DB::table('tipo_container')->insertGetId(['nome' => "20' DC", 'tipo_embarque' => 'm']);
        DB::table('cotacao_expo_container')->insert([
            ['cotacao_expo_id' => $this->quotation, 'tipo_container_id' => $this->equipment, 'quantidade' => 1],
            ['cotacao_expo_id' => $this->quotation, 'tipo_container_id' => $twenty, 'quantidade' => 1],
        ]);
        $this->item($this->freight, ['tipo_container_id' => $this->equipment, 'valor_venda' => 1500, 'local' => '0', 'all_in' => '0']);
        $bl = $this->expense('BL FEE');
        $this->item($bl, ['valor_venda' => 50, 'local' => '0', 'all_in' => '0']);
        $thc = $this->expense('THC');
        $this->item($thc, ['valor_venda' => 0, 'local' => '1', 'moeda_venda_id' => self::BRL]);
        $this->item($this->expense('ISPS'), ['tipo_container_id' => $twenty, 'valor_venda' => 20, 'local' => '1']);
        $this->item($this->freight, ['tipo_container_id' => $twenty, 'valor_venda' => 40, 'local' => '2']);
        $this->item($this->expense('LACRE'), ['valor_venda' => 10, 'local' => '1', 'oculta' => '1']);
        $this->item($this->expense('BAF'), ['tipo_container_id' => $twenty, 'all_in' => '1']);
        $this->item(26, ['valor_venda' => 300, 'local' => '1']);

        $data = $this->data();

        $this->assertFalse($data['lcl']);
        $this->assertSame(["40' HC", "20' DC"], array_column($data['containers'], 'name'));
        $this->assertSame([
            // a linha do frete do equipamento vale mesmo sendo de destino, como no legado
            ['label' => 'OCEAN FREIGHT / CTR', 'values' => ['USD 1.500,00', 'USD 40,00']],
            // a despesa por BL, sem equipamento, vale nas duas colunas
            ['label' => 'BL FEE / CTR', 'values' => ['USD 50,00', 'USD 50,00']],
        ], [...$data['freight'], ...$data['others']]);
        // por nome; a taxa por BL zerada só mostra a moeda; a oculta e a de OWS ficam de fora
        $this->assertSame([
            ['label' => 'ISPS / CTR', 'values' => ['', 'USD 20,00']],
            ['label' => 'THC / CTR', 'values' => ['R$', 'R$']],
        ], $data['origin']);
        $this->assertSame([['label' => 'OCEAN FREIGHT / CTR', 'values' => ['', 'USD 40,00']]], $data['destination']);
        $this->assertSame('BAF / CTR', $data['all_in']);
        $this->assertSame(["40' HC: ", "20' DC: BAF / CTR"], $data['all_in_by_container']);
    }

    public function test_less_than_container_quotation_uses_the_weight_or_the_volume(): void
    {
        DB::table('cotacao_expo')->where('cotacao_expo_id', $this->quotation)->update(['peso' => 2500, 'volume' => 2]);
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $this->quotation, 'tipo_container_id' => self::LCL, 'quantidade' => 1]);
        DB::table('fin_expenses')->where('id', $this->freight)->update(['ref_unity' => self::WM]);
        // o frete W/M soma todas as linhas dele, inclusive as de origem e destino, cada uma com o fator 2,5 ou o mínimo,
        // e o W/M é o da última linha: 50 (mínimo) + 100 + 12,50 + 12,50
        $this->item($this->freight, ['tipo_container_id' => self::LCL, 'valor_venda' => 10, 'venda_minimo' => 50, 'local' => '0']);
        $this->item($this->freight, ['tipo_container_id' => self::LCL, 'valor_venda' => 40, 'venda_minimo' => 0, 'local' => '0']);
        $handling = $this->expense('HANDLING');
        DB::table('fin_expenses')->where('id', $handling)->update(['ref_unity' => self::WM]);
        $this->item($handling, ['tipo_container_id' => self::LCL, 'valor_venda' => 10, 'venda_minimo' => 40, 'local' => '0', 'all_in' => '0']);
        $this->item($handling, ['tipo_container_id' => self::LCL, 'valor_venda' => 20, 'local' => '1']);
        $this->item($this->freight, ['tipo_container_id' => self::LCL, 'valor_venda' => 5, 'local' => '1']);
        $this->item($this->freight, ['tipo_container_id' => self::LCL, 'valor_venda' => 5, 'local' => '2']);

        $data = $this->data();

        $this->assertTrue($data['lcl']);
        $this->assertSame(2.5, $data['factor']);
        $this->assertSame([['label' => 'OCEAN FREIGHT / WM', 'values' => ['USD 5,00', 'USD 50,00', 'USD 175,00']]], $data['freight']);
        // cada linha gravada da outra despesa sai no frete, até a da origem; abaixo do mínimo, o total é o mínimo
        $this->assertSame([
            ['label' => 'HANDLING / WM', 'values' => ['USD 10,00', 'USD 40,00', 'USD 40,00']],
            ['label' => 'HANDLING / WM', 'values' => ['USD 20,00', '', 'USD 50,00']],
        ], $data['others']);
        // a origem não repete o frete; o destino repete
        $this->assertSame([['label' => 'HANDLING / WM', 'values' => ['USD 20,00', '', 'USD 50,00']]], $data['origin']);
        $this->assertSame([['label' => 'OCEAN FREIGHT / WM', 'values' => ['USD 5,00', '', 'USD 12,50']]], $data['destination']);
    }

    public function test_the_factor_is_the_greater_of_tons_and_cubic_meters(): void
    {
        $this->assertSame(3.0, QuotationPdfData::factor(new CotacaoExpo(['peso' => 2500, 'volume' => 3])));
        $this->assertSame(2.5, QuotationPdfData::factor(new CotacaoExpo(['peso' => 2500, 'volume' => 0])));
        $this->assertNull(QuotationPdfData::factor(new CotacaoExpo(['peso' => 0, 'volume' => null])));
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return app(QuotationPdfData::class)(CotacaoExpo::find($this->quotation));
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(int $expense, array $attributes): void
    {
        if (! DB::table('fin_expenses')->where('id', $expense)->exists()) {
            DB::table('fin_expenses')->insert(['id' => $expense, 'name' => 'OWS', 'ref_unity' => 2]);
        }

        DB::table('cotacao_expo_item')->insert($attributes + [
            'cotacao_expo_id' => $this->quotation, 'despesa_id' => $expense, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD,
            'valor_compra' => 0, 'valor_venda' => 0, 'tipo_cobranca' => 'p',
        ]);
    }
}
