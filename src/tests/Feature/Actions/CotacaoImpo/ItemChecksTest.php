<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\ItemChecks;
use App\Models\CotacaoImpo;
use Illuminate\Support\Facades\DB;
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

    public function test_shows_the_matrices_whose_value_differs_from_the_sale(): void
    {
        $expense = $this->expense();
        $item = $this->item($expense, ['valor_venda' => 1200, 'moeda_venda_id' => self::USD]);
        $this->personMatrix($this->client, $expense, ['expense_value' => 1500]);
        $this->brokerMatrix($expense, ['expense_value' => 300]);

        $this->assertSame("Valor na Cotação: USD 1.200,00\n\nMatriz Cliente: USD 1.500,00\nMatriz Despachante: R$ 300,00", $this->checks()[$item]['difference']);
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
