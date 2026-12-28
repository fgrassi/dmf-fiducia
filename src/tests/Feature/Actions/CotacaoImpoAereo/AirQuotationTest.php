<?php

namespace Tests\Feature\Actions\CotacaoImpoAereo;

use App\Actions\CotacaoImpoAereo\DuplicateQuotation;
use App\Actions\CotacaoImpoAereo\QuotationPdf;
use App\Actions\CotacaoImpoAereo\SaveItem;
use App\Actions\CotacaoImpoAereo\SaveQuotation;
use App\Models\CotacaoImpoAereo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AirQuotationTest extends TestCase
{
    use LegacySchema;

    private const USD = 2;

    private const EUR = 3;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
        DB::table('cotacao_booking')->insert(['sequencia' => 41]);
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente', 'ctr_blacklist' => 0], ['pessoa_id' => 2, 'nome' => 'Bloqueado', 'ctr_blacklist' => 1]]);
        DB::table('paises')->insert([['paises_id' => 3, 'nome' => 'Brasil'], ['paises_id' => 4, 'nome' => 'China']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai', 'ref_pais' => 4, 'tipo' => 'a'], ['porto_id' => 2, 'nome' => 'Guarulhos', 'ref_pais' => 3, 'tipo' => 'a']]);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD'], ['id' => self::EUR, 'name' => 'Euro', 'symbol' => 'EUR']]);
        DB::table('fin_expenses')->insert([
            ['id' => CotacaoImpoAereo::AIR_FREIGHT, 'name' => 'Frete Aéreo', 'ref_unity' => 3, 'operation_type' => 'i'],
            ['id' => 80, 'name' => 'Fuel', 'ref_unity' => 1, 'operation_type' => 'i'],
            ['id' => 81, 'name' => 'Handling', 'ref_unity' => 1, 'operation_type' => 'b'],
        ]);
        DB::table('vendedor')->insert([['vendedor_id' => 1, 'nome' => 'Bia', 'deleted_at' => null], ['vendedor_id' => 2, 'nome' => 'Saiu', 'deleted_at' => '2026-01-01']]);
        DB::table('incoterm')->insert(['incoterm_id' => 1, 'nome' => 'FCA']);
        DB::table('cia_aerea')->insert(['id' => 1, 'name' => 'LATAM']);
        DB::table('tipo_container')->insert(['tipo_container_id' => 20, 'nome' => 'Aéreo', 'tipo' => 'aereo', 'tipo_embarque' => 'a']);
    }

    public function test_a_new_quotation_gets_the_ref_reference_and_keeps_it_on_update(): void
    {
        $quotation = app(SaveQuotation::class)($this->data(['rota' => null, 'peso' => '']), $this->user);

        $this->assertSame('REFAS42-'.now()->format('y'), $quotation->referencia);
        $this->assertSame(['', 0.0, 's'], [$quotation->rota, $quotation->peso, $quotation->mostra_somatorio_iof]);

        app(SaveQuotation::class)($this->data(['rota' => 'GRU-SHA', 'agente_id' => null]), $this->user, $quotation);

        $this->assertSame(['REFAS42-'.now()->format('y'), 'GRU-SHA'], [$quotation->refresh()->referencia, $quotation->rota]);
    }

    public function test_a_blacklisted_client_or_a_missing_field_is_refused(): void
    {
        $this->assertRefused('O cliente selecionado está na blacklist do sistema!', fn () => app(SaveQuotation::class)($this->data(['pessoa_id' => 2]), $this->user));
        $this->assertRefused('É necessário selecionar a Cia Aérea!', fn () => app(SaveQuotation::class)($this->data(['cia_aerea_id' => null]), $this->user));
        $this->assertRefused('É necessário informar uma Data de Validade!', fn () => app(SaveQuotation::class)($this->data(['validade' => null]), $this->user));
        $this->assertDatabaseCount('cotacao_impo_aereo', 0);
    }

    public function test_without_a_sale_the_item_sells_the_cost_plus_profit_in_the_cost_currency(): void
    {
        $quotation = $this->quotation();

        $byProfit = app(SaveItem::class)($quotation, $this->item(['valor_compra' => 100, 'profit' => 25, 'valor_venda' => '', 'moeda_venda_id' => self::EUR]));
        $bySale = app(SaveItem::class)($quotation, $this->item(['valor_compra' => 100, 'profit' => 25, 'valor_venda' => 140, 'moeda_venda_id' => self::EUR]));

        $this->assertSame([125.0, self::USD], [$byProfit->valor_venda, (int) $byProfit->moeda_venda_id]);
        $this->assertSame([140.0, self::EUR], [$bySale->valor_venda, (int) $bySale->moeda_venda_id]);
    }

    public function test_an_item_needs_the_equipment_and_a_weight_measure_one_its_minimums(): void
    {
        $quotation = $this->quotation();

        $this->assertRefused('Informe o Equipamento!', fn () => app(SaveItem::class)($quotation, $this->item(['tipo_container_id' => null])));
        $this->assertRefused('Para despesas do tipo W/M é preciso informar o Custo Mínimo', fn () => app(SaveItem::class)($quotation, $this->item(['despesa_id' => CotacaoImpoAereo::AIR_FREIGHT])));
        $this->assertDatabaseCount('cotacao_impo_aereo_item', 0);
    }

    public function test_the_copy_takes_the_items_and_drops_a_seller_who_left(): void
    {
        $quotation = $this->quotation(['vendedor_id' => 2]);
        app(SaveItem::class)($quotation, $this->item(['valor_compra' => 10, 'valor_venda' => 12]));

        $copy = app(DuplicateQuotation::class)($quotation, $this->user);

        $this->assertSame(['REFAS43-'.now()->format('y'), null], [$copy->referencia, $copy->vendedor_id]);
        $this->assertSame([12.0], $copy->items()->pluck('valor_venda')->all());
        $this->assertSame(2, (int) $quotation->refresh()->vendedor_id);
    }

    public function test_the_pdf_values_follow_the_weight_factor_the_freight_share_and_the_iof(): void
    {
        // 1 m³ / 0,006 = 166,67 kg cubados, acima dos 100 kg de peso.
        $quotation = $this->quotation(['peso' => 100, 'volume' => 1, 'mostra_somatorio_iof' => 's']);
        $save = app(SaveItem::class);
        $save($quotation, $this->item(['despesa_id' => CotacaoImpoAereo::AIR_FREIGHT, 'valor_venda' => 3, 'compra_minimo' => 1, 'venda_minimo' => 100, 'iof' => true]));
        $save($quotation, $this->item(['despesa_id' => 80, 'valor_venda' => 1, 'perc' => 10, 'all_in' => true]));
        $save($quotation, $this->item(['despesa_id' => 81, 'valor_venda' => 50, 'moeda_compra_id' => 1, 'moeda_venda_id' => 1, 'tipo_despesa' => 'd', 'iof' => true]));
        $save($quotation, $this->item(['despesa_id' => 81, 'valor_venda' => 30, 'venda_minimo' => 40, 'tipo_despesa' => 'o', 'observacao' => 'Por AWB']));

        $data = app(QuotationPdf::class)->data($quotation);

        $this->assertEqualsWithDelta(500.0, $data['freight'][0]['total'], 0.001);
        $this->assertEqualsWithDelta([50.0, 50.0], [$data['freight'][1]['unit'], $data['freight'][1]['total']], 0.001);
        $this->assertSame([30.0, 40.0, 'Por AWB'], [$data['origin'][0]['total'], $data['origin'][0]['minimum'], $data['origin'][0]['note']]);
        $this->assertEqualsWithDelta(['USD' => 17.5], $data['iof'], 0.001);
        // 500 + 50 + 40 (o mínimo da origem) + o IOF, e o real sem IOF.
        $this->assertEqualsWithDelta(['USD' => 607.5, 'R$' => 50.0], $data['sums'], 0.001);
        $this->assertSame('Fuel', $data['all_in']);

        $quotation->forceFill(['mostra_somatorio_iof' => 'n'])->save();
        $this->assertEqualsWithDelta(590.0, app(QuotationPdf::class)->data($quotation)['sums']['USD'], 0.001);
    }

    public function test_the_currencies_are_summed_in_the_order_of_the_pdf_sections(): void
    {
        $quotation = $this->quotation();
        app(SaveItem::class)($quotation, $this->item(['valor_venda' => 10, 'tipo_despesa' => 'd']));
        app(SaveItem::class)($quotation, $this->item(['valor_venda' => 5, 'tipo_despesa' => 'o', 'moeda_venda_id' => self::EUR]));

        $this->assertSame(['EUR', 'USD'], array_keys(app(QuotationPdf::class)->data($quotation)['sums']));
    }

    public function test_the_pdf_moves_rows_that_do_not_fit_to_a_new_page(): void
    {
        $quotation = $this->quotation(['observacao' => 'Carga empilhável']);
        app(SaveItem::class)($quotation, $this->item(['valor_venda' => 10]));

        $this->assertSame(1, app(QuotationPdf::class)->render($quotation)->getNumPages());

        foreach (range(1, 40) as $row) {
            app(SaveItem::class)($quotation, $this->item(['valor_venda' => $row, 'tipo_despesa' => 'd']));
        }

        $this->assertSame(2, app(QuotationPdf::class)->render($quotation)->getNumPages());
    }

    private function assertRefused(string $message, callable $call): void
    {
        try {
            $call();
            $this->fail("Esperava a recusa: {$message}");
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function quotation(array $overrides = []): CotacaoImpoAereo
    {
        return app(SaveQuotation::class)($this->data($overrides), $this->user);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function data(array $overrides = []): array
    {
        return [
            'pessoa_id' => 1, 'vendedor_id' => 1, 'cia_aerea_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'incoterm_id' => 1,
            'transit_time' => '5', 'frequencia' => 'Diária', 'validade' => '2026-12-31', 'rota' => 'SHA-GRU', 'fatura' => 'PO 1',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        return [
            'despesa_id' => 80, 'tipo_container_id' => 20, 'tipo_cobranca' => 'p', 'tipo_despesa' => 'f',
            'moeda_compra_id' => self::USD, 'valor_compra' => 0, 'moeda_venda_id' => self::USD,
            ...$overrides,
        ];
    }
}
