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

    public function test_a_weight_measure_expense_needs_the_minimum_cost_and_sale(): void
    {
        $wm = DB::table('fin_expenses')->insertGetId(['name' => 'Frete W/M', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'e']);

        $this->assertRefused(['despesa_id' => $wm, 'venda_minimo' => 10], 'Para despesas do tipo W/M é preciso informar o Custo Mínimo');
        $this->assertRefused(['despesa_id' => $wm, 'compra_minimo' => 10], 'Para despesas do tipo W/M é preciso informar a Venda Mínima');
        $this->save(['despesa_id' => $wm, 'compra_minimo' => 10, 'venda_minimo' => 12]);
        $this->assertDatabaseCount('cotacao_expo_item', 1);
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
