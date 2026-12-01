<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\SaveItem;
use App\Actions\CotacaoImpo\SellAtCost;
use App\Models\CotacaoImpoItem;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SaveItemTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        // Os primeiros ids são de despesas com regra própria (1 é o Ocean Freight).
        DB::table('fin_expenses')->insert(['id' => 5000, 'name' => 'Reserva de ids', 'ref_currency' => self::BRL, 'ref_unity' => 2]);
    }

    public function test_saves_the_expense_with_the_blank_values_of_the_legacy(): void
    {
        $quotation = $this->quotation();

        app(SaveItem::class)($quotation, $this->data(['compra_minimo' => 0, 'venda_minimo' => '', 'valor_venda' => '', 'moeda_venda_id' => '']));

        $this->assertSame(
            [['valor_compra' => 100.0, 'compra_minimo' => null, 'valor_venda' => null, 'venda_minimo' => null, 'moeda_venda_id' => null, 'observacao' => '', 'tipo_container_id' => $this->equipment]],
            $this->items($quotation, 'valor_compra', 'compra_minimo', 'valor_venda', 'venda_minimo', 'moeda_venda_id', 'observacao', 'tipo_container_id'),
        );
    }

    public function test_a_positive_profit_replaces_the_sale_with_the_cost_plus_profit_in_the_cost_currency(): void
    {
        $quotation = $this->quotation();

        app(SaveItem::class)($quotation, $this->data(['profit' => 25, 'valor_venda' => 500, 'moeda_venda_id' => self::BRL]));

        $this->assertSame([['valor_venda' => 125.0, 'moeda_venda_id' => self::USD]], $this->items($quotation, 'valor_venda', 'moeda_venda_id'));
    }

    public function test_editing_keeps_the_equipment_when_blank_and_the_matrix_origin(): void
    {
        $quotation = $this->quotation();
        $item = app(SaveItem::class)($quotation, $this->data());
        $item->forceFill(['fin_expenses_matrix_id' => 7, 'due_from' => '2026-01-01'])->save();

        app(SaveItem::class)($quotation, $this->data(['tipo_container_id' => null, 'valor_compra' => 80, 'iof' => false]), $item);

        $this->assertSame(
            [['valor_compra' => 80.0, 'tipo_container_id' => $this->equipment, 'fin_expenses_matrix_id' => 7, 'iof' => 0]],
            $this->items($quotation, 'valor_compra', 'tipo_container_id', 'fin_expenses_matrix_id', 'iof'),
        );
    }

    #[TestWith(['despesa_id', 'Informe a Despesa!'])]
    #[TestWith(['moeda_compra_id', 'Informe a Moeda de Compra!'])]
    #[TestWith(['tipo_cobranca', 'Informe o Tipo de Cobrança!'])]
    public function test_requires_the_fields_the_legacy_screen_required(string $field, string $message): void
    {
        $this->assertRefused([$field => null], $message);
    }

    #[TestWith([1, 2])]
    #[TestWith([2, 1])]
    public function test_refuses_the_ocean_freight_in_reais(int $purchase, int $sale): void
    {
        $this->assertRefused(
            ['despesa_id' => $this->fixedExpense(1), 'moeda_compra_id' => $purchase, 'moeda_venda_id' => $sale],
            'O Frete Internacional não pode ser lançado em R$!',
        );
    }

    public function test_requires_reais_for_the_local_fee_only_when_the_destination_is_brazil_and_it_is_not_an_origin_charge(): void
    {
        $thc = $this->fixedExpense(12);
        $dollars = ['despesa_id' => $thc, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD];

        $this->assertRefused($dollars, 'Essa taxa deve ser lançada com a moeda de Compra e Venda em R$! (o país de destino é o Brasil)');

        $quotation = $this->quotation();
        app(SaveItem::class)($quotation, $this->data($dollars + ['origem' => true]));

        DB::table('porto')->where('porto_id', $this->destination)->update(['ref_pais' => 99]);
        app(SaveItem::class)($quotation, $this->data($dollars));

        $this->assertCount(2, $this->items($quotation, 'despesa_id'));
    }

    #[TestWith(['compra_minimo', 'Para despesas do tipo W/M é preciso informar o Custo Mínimo!'])]
    #[TestWith(['venda_minimo', 'Para despesas do tipo W/M é preciso informar a Venda Mínima!'])]
    public function test_requires_the_minimums_of_a_weight_or_measure_expense(string $field, string $message): void
    {
        $expense = DB::table('fin_expenses')->insertGetId(['name' => 'Frete LCL', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'i']);

        $this->assertRefused(['despesa_id' => $expense, 'compra_minimo' => 10, 'venda_minimo' => 10, $field => 0], $message);
    }

    public function test_refuses_an_expense_of_another_quotation(): void
    {
        $item = app(SaveItem::class)($this->quotation(), $this->data());

        $this->expectException(DomainException::class);

        app(SaveItem::class)($this->quotation(), $this->data(), $item);
    }

    public function test_selling_at_cost_copies_the_cost_and_its_currency_to_the_sale(): void
    {
        $item = app(SaveItem::class)($this->quotation(), $this->data(['valor_venda' => 500, 'moeda_venda_id' => self::BRL]));

        app(SellAtCost::class)($item);

        $saved = CotacaoImpoItem::find($item->getKey());
        $this->assertSame([100.0, self::USD], [(float) $saved->valor_venda, (int) $saved->moeda_venda_id]);
    }

    /** @param  array<string, mixed>  $changes */
    private function assertRefused(array $changes, string $message): void
    {
        $quotation = $this->quotation();

        try {
            app(SaveItem::class)($quotation, $this->data($changes));
            $this->fail('A despesa deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame([], $this->items($quotation, 'despesa_id'));
    }

    private function fixedExpense(int $id): int
    {
        DB::table('fin_expenses')->insert(['id' => $id, 'name' => "Despesa {$id}", 'ref_currency' => self::BRL, 'ref_unity' => 2, 'operation_type' => 'i']);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function data(array $changes = []): array
    {
        return $changes + [
            'despesa_id' => $changes['despesa_id'] ?? $this->expense('Handling'),
            'tipo_container_id' => $this->equipment,
            'tipo_cobranca' => 'p',
            'moeda_compra_id' => self::USD,
            'valor_compra' => 100,
            'moeda_venda_id' => self::USD,
            'valor_venda' => 150,
            'iof' => true,
        ];
    }
}
