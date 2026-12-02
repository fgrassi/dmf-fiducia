<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\SaveItem;
use App\Actions\CotacaoExpo\SellAtCost;
use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SaveItemTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private CotacaoExpo $quotation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->quotation = CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'armador_id' => $this->carrier,
            'transit_time' => 30, 'validade' => '2026-12-31', 'created_at' => '2026-11-01 10:00:00',
        ]));
    }

    public function test_saves_the_expense_with_the_chosen_values(): void
    {
        $item = $this->save([
            'valor_compra' => 100, 'valor_venda' => 130, 'moeda_venda_id' => self::BRL, 'tipo_container_id' => $this->equipment,
            'tipo_cobranca' => 'c', 'local' => 2, 'all_in' => true, 'oculta' => true, 'compra_minimo' => 20, 'venda_minimo' => 25,
        ]);

        $this->assertEquals(
            [
                'cotacao_expo_id' => $this->quotation->getKey(), 'moeda_compra_id' => self::USD, 'valor_compra' => 100, 'moeda_venda_id' => self::BRL,
                'valor_venda' => 130, 'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c', 'local' => 2, 'all_in' => 1, 'oculta' => 1,
                'compra_minimo' => 20, 'venda_minimo' => 25,
            ],
            collect((array) DB::table('cotacao_expo_item')->where('cotacao_expo_item_id', $item->getKey())->first())
                ->only(['cotacao_expo_id', 'moeda_compra_id', 'valor_compra', 'moeda_venda_id', 'valor_venda', 'tipo_container_id', 'tipo_cobranca', 'local', 'all_in', 'oculta', 'compra_minimo', 'venda_minimo'])
                ->all(),
        );
    }

    public function test_a_profit_makes_the_sale_the_cost_plus_the_profit_in_the_cost_currency(): void
    {
        $item = $this->save(['valor_compra' => 100, 'profit' => 15, 'valor_venda' => 999, 'moeda_venda_id' => self::BRL]);

        $this->assertEquals([115, self::USD], [$item->fresh()->valor_venda, $item->fresh()->moeda_venda_id]);
    }

    public function test_without_a_sale_it_stays_empty_and_without_equipment_it_applies_to_all(): void
    {
        $item = $this->save(['valor_compra' => 100, 'valor_venda' => '', 'moeda_venda_id' => '', 'tipo_container_id' => '']);

        $this->assertSame([null, null, null], [$item->fresh()->valor_venda, $item->fresh()->moeda_venda_id, $item->fresh()->tipo_container_id]);
    }

    public function test_edits_an_existing_expense_and_a_minimum_left_blank_is_cleared(): void
    {
        $item = $this->save(['valor_compra' => 100, 'compra_minimo' => 20]);

        $this->save(['valor_compra' => 120, 'compra_minimo' => ''], $item);

        $this->assertEquals([120, null], [$item->fresh()->valor_compra, $item->fresh()->compra_minimo]);
        $this->assertDatabaseCount('cotacao_expo_item', 1);
    }

    public function test_the_expense_and_the_cost_currency_are_required(): void
    {
        $this->assertRefused(['despesa_id' => null], 'Informe a Despesa!');
        $this->assertRefused(['moeda_compra_id' => null], 'Informe a Moeda de Compra!');
        $this->assertDatabaseCount('cotacao_expo_item', 0);
    }

    public function test_a_weight_measure_expense_needs_the_minimum_cost_and_sale(): void
    {
        $wm = DB::table('fin_expenses')->insertGetId(['name' => 'Frete W/M', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'e']);

        $this->assertRefused(['despesa_id' => $wm, 'venda_minimo' => 10], 'Para despesas do tipo W/M é preciso informar o Custo Mínimo');
        $this->assertRefused(['despesa_id' => $wm, 'compra_minimo' => 10], 'Para despesas do tipo W/M é preciso informar a Venda Mínima');
        $this->save(['despesa_id' => $wm, 'compra_minimo' => 10, 'venda_minimo' => 12]);
        $this->assertDatabaseCount('cotacao_expo_item', 1);
    }

    public function test_an_expense_of_another_quotation_is_not_edited(): void
    {
        $other = CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId(['pessoa_id' => $this->client, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'armador_id' => 0, 'transit_time' => 1, 'validade' => '2026-12-31', 'created_at' => '2026-11-01 10:00:00']));
        $item = app(SaveItem::class)($other, $this->data(['valor_compra' => 5]));

        try {
            $this->save(['valor_compra' => 999], $item);
            $this->fail('A despesa de outra cotação não pode ser editada.');
        } catch (DomainException $e) {
            $this->assertSame('A despesa é de outra cotação!', $e->getMessage());
        }

        $this->assertEquals(5, $item->fresh()->valor_compra);
    }

    public function test_selling_at_cost_copies_the_sale_value_minimum_and_currency_from_the_purchase(): void
    {
        $item = $this->save(['valor_compra' => 100, 'compra_minimo' => 20, 'valor_venda' => 300, 'venda_minimo' => 90, 'moeda_venda_id' => self::BRL]);

        app(SellAtCost::class)($item);

        $item = CotacaoExpoItem::find($item->getKey());
        $this->assertEquals([100, 20, self::USD], [$item->valor_venda, $item->venda_minimo, $item->moeda_venda_id]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function save(array $overrides, ?CotacaoExpoItem $item = null): CotacaoExpoItem
    {
        return app(SaveItem::class)($this->quotation, $this->data($overrides), $item);
    }

    /** @param  array<string, mixed>  $overrides */
    private function assertRefused(array $overrides, string $message): void
    {
        try {
            $this->save($overrides);
            $this->fail('A despesa deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function data(array $overrides = []): array
    {
        return $overrides + ['despesa_id' => DB::table('fin_expenses')->value('id') ?? $this->expense(), 'moeda_compra_id' => self::USD, 'tipo_cobranca' => 'p'];
    }
}
