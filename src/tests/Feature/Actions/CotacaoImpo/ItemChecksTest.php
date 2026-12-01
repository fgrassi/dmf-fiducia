<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\ItemChecks;
use App\Models\CotacaoImpo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ItemChecksTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private CotacaoImpo $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);
        $this->record = $this->quotation();
    }

    #[TestWith([100, 109.99, 'c', self::USD, true])]
    #[TestWith([100, 110, 'c', self::USD, false])]
    #[TestWith([100, 100, 'c', self::USD, false])]
    #[TestWith([100, 90, 'c', self::USD, false])]
    #[TestWith([0, 5, 'c', self::USD, false])]
    #[TestWith([100, 105, 'p', self::USD, false])]
    #[TestWith([100, 105, 'c', self::BRL, false])]
    public function test_marks_the_low_margin_like_the_legacy(float $cost, float $sale, string $billing, int $saleCurrency, bool $marked): void
    {
        $item = $this->item($this->expense(), ['valor_compra' => $cost, 'valor_venda' => $sale, 'tipo_cobranca' => $billing, 'moeda_venda_id' => $saleCurrency]);

        $this->assertSame($marked, $this->checks()[$item]['low_margin']);
    }

    public function test_marks_the_matrices_that_have_the_expense_for_the_equipment(): void
    {
        $expense = $this->expense();
        $item = $this->item($expense);
        $loose = $this->item($expense, ['tipo_container_id' => null]);
        $this->carrierMatrix($expense, ['type' => 'e', 'ref_equipamento' => $this->equipment]);
        $this->brokerMatrix($expense);
        $this->personMatrix($this->client, $expense, ['porto_id' => $this->destination, 'ref_equipamento' => $this->equipment + 1]);

        $checks = $this->checks();

        $this->assertSame([true, true, false], [$checks[$item]['carrier'], $checks[$item]['broker'], $checks[$item]['client']]);
        // Sem equipamento no item, a linha presa a um equipamento não conta.
        $this->assertSame([false, true, false], [$checks[$loose]['carrier'], $checks[$loose]['broker'], $checks[$loose]['client']]);
    }

    #[TestWith([['due_to' => '2027-01-01']])]
    #[TestWith([['due_from' => '2026-11-19']])]
    #[TestWith([['porto_id' => 9999]])]
    public function test_ignores_the_client_rows_that_ended_did_not_start_or_are_of_another_port(array $row): void
    {
        $expense = $this->expense();
        $item = $this->item($expense, ['valor_venda' => 10]);
        $this->personMatrix($this->client, $expense, $row);

        $checks = $this->checks()[$item];

        $this->assertSame([false, null], [$checks['client'], $checks['difference']]);
    }

    public function test_shows_the_matrices_whose_value_differs_from_the_sale(): void
    {
        $expense = $this->expense();
        $item = $this->item($expense, ['valor_venda' => 1200, 'moeda_venda_id' => self::USD]);
        $this->personMatrix($this->client, $expense, ['expense_value' => 1500]);
        $this->brokerMatrix($expense, ['expense_value' => 300]);

        $this->assertSame("Valor na Cotação: USD 1.200,00\n\nMatriz Cliente: USD 1.500,00\nMatriz Despachante: R$ 300,00", $this->checks()[$item]['difference']);
    }

    public function test_has_no_difference_when_the_sale_matches_or_is_blank(): void
    {
        $expense = $this->expense();
        $same = $this->item($expense, ['valor_venda' => 200]);
        $blank = $this->item($expense, ['valor_venda' => null]);
        $this->personMatrix($this->client, $expense, ['expense_value' => 200]);

        $checks = $this->checks();

        $this->assertSame([null, null], [$checks[$same]['difference'], $checks[$blank]['difference']]);
    }

    public function test_compares_a_sale_saved_as_zero(): void
    {
        $expense = $this->expense();
        $item = $this->item($expense, ['valor_venda' => 0]);
        $this->personMatrix($this->client, $expense, ['expense_value' => 200]);

        $this->assertSame("Valor na Cotação: 0,00\n\nMatriz Cliente: USD 200,00", $this->checks()[$item]['difference']);
    }

    /** @return array<int, array<string, mixed>> */
    private function checks(): array
    {
        return app(ItemChecks::class)($this->record);
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(int $expense, array $attributes = []): int
    {
        return DB::table('cotacao_impo_item')->insertGetId($attributes + [
            'cotacao_impo_id' => $this->record->getKey(), 'despesa_id' => $expense, 'moeda_compra_id' => self::USD,
            'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c',
        ]);
    }
}
