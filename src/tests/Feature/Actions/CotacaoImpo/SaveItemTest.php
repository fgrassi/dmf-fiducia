<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\SaveItem;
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

    public function test_a_positive_profit_replaces_the_sale_with_the_cost_plus_profit_in_the_cost_currency(): void
    {
        $quotation = $this->quotation();

        app(SaveItem::class)($quotation, $this->data(['profit' => 25, 'valor_venda' => 500, 'moeda_venda_id' => self::BRL]));

        $this->assertSame([['valor_venda' => 125.0, 'moeda_venda_id' => self::USD]], $this->items($quotation, 'valor_venda', 'moeda_venda_id'));
    }

    #[TestWith(['compra_minimo', 'Para despesas do tipo W/M é preciso informar o Custo Mínimo!'])]
    #[TestWith(['venda_minimo', 'Para despesas do tipo W/M é preciso informar a Venda Mínima!'])]
    public function test_requires_the_minimums_of_a_weight_or_measure_expense(string $field, string $message): void
    {
        $expense = DB::table('fin_expenses')->insertGetId(['name' => 'Frete LCL', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'i']);

        $this->assertRefused(['despesa_id' => $expense, 'compra_minimo' => 10, 'venda_minimo' => 10, $field => 0], $message);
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
