<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\CreateQuotation;
use App\Actions\CotacaoExpo\QuotationAttributes;
use App\Actions\CotacaoExpo\UpdateQuotation;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;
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

    public function test_changing_only_texts_keeps_the_expenses_and_records_what_the_legacy_edit_fields_recorded(): void
    {
        $this->originMatrix($this->expense());
        $quotation = $this->created();
        DB::table('cotacao_expo_item')->update(['valor_venda' => 999]);
        $seller = DB::table('vendedor')->insertGetId(['nome' => 'Caio']);

        $this->update($quotation, ['vendedor_id' => $seller, 'transit_time' => 40, 'peso' => 2.5, 'observacao' => 'Nova', 'validade' => '2027-01-31']);

        $this->assertSame([['valor_compra' => 100.0, 'valor_venda' => 999.0]], $this->items($quotation, ['valor_compra', 'valor_venda']));
        $this->assertEqualsCanonicalizing(
            [
                ['vendedor_id', (string) $this->seller, (string) $seller],
                ['transit_time', '30', '40'],
                ['peso', '0', '2.5'],
                ['observacao', '', 'Nova'],
                ['validade', '2026-12-31', '2027-01-31'],
            ],
            DB::table('rastreabilidade_alteracao')->where('tabela', 'cotacao_expo')->get()->map(fn ($row) => [$row->campo, (string) $row->valor_antigo, (string) $row->valor_novo])->all(),
        );
        $this->assertSame(['created_by' => $this->author->getKey()], (array) DB::table('rastreabilidade_alteracao')->where('campo', 'transit_time')->first(['created_by']));
    }

    public function test_the_fields_with_their_own_action_in_the_legacy_are_not_recorded(): void
    {
        $quotation = $this->created();
        $other = DB::table('porto')->insertGetId(['nome' => 'Paranaguá', 'uncode' => 'BRPNG', 'tipo' => 'p', 'ref_pais' => 3]);

        $this->update($quotation, ['porto_origem_id' => $other, 'mostra_armador' => true]);

        $this->assertDatabaseCount('rastreabilidade_alteracao', 0);
        $this->assertSame([$other, '1'], [$quotation->fresh()->porto_origem_id, $quotation->fresh()->getRawOriginal('mostra_armador')]);
    }

    public function test_a_new_origin_port_reimports_the_carrier_matrix_and_keeps_the_old_items(): void
    {
        $old = $this->expense('THC');
        $this->originMatrix($old);
        $quotation = $this->created();
        $other = DB::table('porto')->insertGetId(['nome' => 'Paranaguá', 'uncode' => 'BRPNG', 'tipo' => 'p', 'ref_pais' => 3]);
        $port = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $other]);
        $new = $this->expense('Handling');
        $this->originMatrix($new, ['ref_armador_porto' => $port, 'expense_value' => 55]);

        $this->update($quotation, ['porto_origem_id' => $other]);

        $this->assertSame(
            [['despesa_id' => $old, 'valor_compra' => 100.0], ['despesa_id' => $new, 'valor_compra' => 55.0]],
            $this->items($quotation, ['despesa_id', 'valor_compra']),
        );
    }

    public function test_a_new_carrier_reimports_its_matrix_at_the_origin_port(): void
    {
        $quotation = $this->created();
        $carrier = DB::table('armador')->insertGetId(['nome' => 'ONE']);
        $port = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $carrier, 'ref_porto' => $this->origin]);
        $expense = $this->expense('ISPS');
        $this->originMatrix($expense, ['ref_armador_porto' => $port]);

        $this->update($quotation, ['armador_id' => $carrier]);

        $this->assertSame([['despesa_id' => $expense]], $this->items($quotation, ['despesa_id']));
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

    public function test_the_client_matrix_takes_only_current_lines_of_the_export_origin(): void
    {
        $quotation = $this->created();
        $client = DB::table('pessoa')->insertGetId(['nome' => 'Outro cliente']);
        $kept = $this->expense('Kept', 'i');
        $this->clientMatrix($kept, ['pessoa_id' => $client, 'impor_expor' => 'b', 'porto_id' => $this->origin]);
        foreach ([
            'future' => ['due_from' => '2026-11-19'],
            'ended' => ['due_to' => '2026-11-18'],
            'import' => ['impor_expor' => 'i'],
            'other port' => ['porto_id' => $this->destination],
            'other equipment' => ['ref_equipamento' => $this->equipment + 9],
        ] as $name => $attributes) {
            $this->clientMatrix($this->expense($name, 'b'), $attributes + ['pessoa_id' => $client]);
        }
        $this->clientMatrix($this->expense('Only export', 'e'), ['pessoa_id' => $client]);

        $this->update($quotation, ['pessoa_id' => $client]);

        $this->assertSame([['despesa_id' => $kept]], $this->items($quotation, ['despesa_id']));
    }

    public function test_a_blacklisted_client_is_refused_only_when_it_is_the_one_being_chosen(): void
    {
        $quotation = $this->created();
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctr_blacklist' => 1]);

        $this->update($quotation, ['observacao' => 'Pode editar']);
        $this->assertSame('Pode editar', $quotation->fresh()->observacao);

        $other = DB::table('pessoa')->insertGetId(['nome' => 'Bloqueada', 'ctr_blacklist' => 1]);
        $this->assertRefused($quotation, ['pessoa_id' => $other], 'O cliente selecionado está na blacklist do sistema!');
    }

    public function test_the_creation_required_fields_apply_to_the_edit(): void
    {
        $quotation = $this->created();

        $this->assertRefused($quotation, ['produto_id' => null], 'É necessário informar um Produto!');
        $this->assertRefused($quotation, ['validade' => ''], 'É necessário informar uma Data de Validade!');
        $this->assertRefused($quotation, ['equipamentos' => []], 'É OBRIGATÓRIO selecionar pelo menos um tipo de equipamento!');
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

    public function test_the_lcl_does_not_mix_with_another_equipment_on_the_edit_either(): void
    {
        $quotation = $this->created();

        $this->assertRefused(
            $quotation,
            ['equipamentos' => [['tipo_container_id' => $this->equipment, 'quantidade' => 1], ['tipo_container_id' => QuotationAttributes::LCL_EQUIPMENT, 'quantidade' => 1]]],
            'Não é possível adicionar equipamentos LCL e FCL na mesma cotação',
        );
        $this->assertSame([$this->equipment], DB::table('cotacao_expo_container')->pluck('tipo_container_id')->all());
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

    /** @param  array<string, mixed>  $overrides */
    private function assertRefused(CotacaoExpo $quotation, array $overrides, string $message): void
    {
        try {
            $this->update($quotation, $overrides);
            $this->fail('A edição deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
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
