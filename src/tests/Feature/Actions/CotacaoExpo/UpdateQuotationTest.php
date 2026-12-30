<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\CreateQuotation;
use App\Actions\CotacaoExpo\UpdateQuotation;
use App\Models\CotacaoExpo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class UpdateQuotationTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->author = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1]));
    }

    public function test_a_new_client_imports_only_the_client_matrix_with_its_cost_and_sale_and_leaves_the_minimums(): void
    {
        $carrierExpense = $this->expense('THC', 'b');
        $this->originMatrix($carrierExpense, ['compra_minimo' => 30, 'venda_minimo' => 45]);
        $quotation = $this->created();
        $client = DB::table('pessoa')->insertGetId(['nome' => 'Outro cliente']);
        $mine = $this->expense('Handling', 'b');
        $this->clientMatrix($mine, ['pessoa_id' => $client, 'billing' => 'c', 'moeda_compra_id' => null, 'valor_compra' => 12, 'expense_value' => 20]);
        // a despesa do cliente que já está na cotação, com a mesma cobrança, é atualizada em vez de repetida
        $this->clientMatrix($carrierExpense, ['pessoa_id' => $client, 'valor_compra' => 90, 'expense_value' => 140]);

        $this->update($quotation, ['pessoa_id' => $client]);

        $this->assertEqualsCanonicalizing(
            [
                ['despesa_id' => $carrierExpense, 'valor_compra' => 90.0, 'valor_venda' => 140.0, 'compra_minimo' => 30.0, 'venda_minimo' => 45.0, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD, 'local' => '1'],
                ['despesa_id' => $mine, 'valor_compra' => 12.0, 'valor_venda' => 20.0, 'compra_minimo' => null, 'venda_minimo' => null, 'moeda_compra_id' => self::BRL, 'moeda_venda_id' => self::USD, 'local' => '1'],
            ],
            $this->items($quotation, ['despesa_id', 'valor_compra', 'valor_venda', 'compra_minimo', 'venda_minimo', 'moeda_compra_id', 'moeda_venda_id', 'local']),
        );
    }

    public function test_a_new_equipment_gets_the_carrier_matrix_a_removed_one_takes_its_expenses_and_the_quantity_is_recorded(): void
    {
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $reefer = DB::table('tipo_container')->insertGetId(['nome' => "40' RF", 'tipo_embarque' => 'm']);
        $own = $this->expense('Only HC');
        $this->originMatrix($own, ['ref_equipamento' => $this->equipment]);
        $reeferExpense = $this->expense('Plug');
        $this->originMatrix($reeferExpense, ['ref_equipamento' => $reefer]);
        $quotation = $this->created();

        $this->update($quotation, ['equipamentos' => [['tipo_container_id' => $this->equipment, 'quantidade' => 3], ['tipo_container_id' => $reefer, 'quantidade' => 9]]]);

        $this->assertSame(
            [[$this->equipment, 3], [$reefer, 1]],
            DB::table('cotacao_expo_container')->orderBy('cotacao_expo_container_id')->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all(),
        );
        $this->assertEqualsCanonicalizing([['despesa_id' => $own], ['despesa_id' => $reeferExpense]], $this->items($quotation, ['despesa_id']));
        $this->assertDatabaseHas('rastreabilidade_alteracao', ['tabela' => 'cotacao_expo_container', 'campo' => 'quantidade', 'valor_antigo' => '1', 'valor_novo' => '3']);

        $this->update($quotation, ['equipamentos' => [['tipo_container_id' => $reefer, 'quantidade' => 1], ['tipo_container_id' => $dry, 'quantidade' => 1]]]);

        $this->assertSame([['despesa_id' => $reeferExpense]], $this->items($quotation, ['despesa_id']));
        $this->assertEqualsCanonicalizing([$reefer, $dry], DB::table('cotacao_expo_container')->pluck('tipo_container_id')->all());
    }

    public function test_an_old_quotation_without_equipment_rows_saves_the_ones_of_its_expenses_on_the_first_edit(): void
    {
        $quotation = $this->created();
        DB::table('cotacao_expo_container')->delete();
        DB::table('cotacao_expo_item')->insert(['cotacao_expo_id' => $quotation->getKey(), 'despesa_id' => $this->expense(), 'moeda_compra_id' => self::USD, 'tipo_container_id' => $this->equipment]);

        $this->update($quotation, ['equipamentos' => [['tipo_container_id' => $this->equipment, 'quantidade' => 2]]]);

        $this->assertSame([[$this->equipment, 2]], DB::table('cotacao_expo_container')->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all());
        $this->assertDatabaseCount('cotacao_expo_item', 1);
    }

    private function created(): CotacaoExpo
    {
        return app(CreateQuotation::class)($this->data() + ['equipamentos' => [$this->equipment]], $this->author);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return [
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'porto_origem_id' => $this->origin,
            'porto_destino_id' => $this->destination, 'produto_id' => $this->product, 'transit_time' => 30, 'transbordo' => 'DIRETO',
            'frequencia' => 'Semanal', 'validade' => '2026-12-31',
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function update(CotacaoExpo $quotation, array $overrides): CotacaoExpo
    {
        $current = DB::table('cotacao_expo_container')->where('cotacao_expo_id', $quotation->getKey())->get()
            ->map(fn ($row) => ['tipo_container_id' => $row->tipo_container_id, 'quantidade' => $row->quantidade])->all();

        return app(UpdateQuotation::class)($quotation->fresh(), $overrides + $this->data() + ['equipamentos' => $current], $this->author);
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function items(CotacaoExpo $quotation, array $columns): array
    {
        return DB::table('cotacao_expo_item')
            ->where('cotacao_expo_id', $quotation->getKey())
            ->orderBy('cotacao_expo_item_id')
            ->get($columns)
            ->map(fn (object $row) => (array) $row)
            ->all();
    }
}
