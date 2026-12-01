<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\ImportMatrixValues;
use App\Actions\CotacaoImpo\UpdateQuotation;
use App\Models\CotacaoImpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class UpdateQuotationTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->author = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1]));
    }

    public function test_a_new_carrier_reimports_only_the_carrier_matrix_and_keeps_the_old_items(): void
    {
        $old = $this->expense('THC');
        $this->carrierMatrix($old);
        $mine = $this->expense('Handling');
        $this->personMatrix($this->client, $mine, ['valor_compra' => 10]);
        $quotation = $this->imported();
        DB::table('cotacao_impo_item')->where('despesa_id', $mine)->update(['valor_venda' => 999]);

        $carrier = DB::table('armador')->insertGetId(['nome' => 'ONE']);
        $port = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $carrier, 'ref_porto' => $this->destination]);
        $new = $this->expense('ISPS');
        $this->carrierMatrix($new, ['ref_armador_porto' => $port, 'expense_value' => 55]);

        $this->update($quotation, ['armador_id' => $carrier]);

        // O item do armador anterior fica, como no legado, e o do cliente não é reimportado.
        $this->assertSame(
            [
                ['despesa_id' => $old, 'valor_compra' => 100.0, 'valor_venda' => null],
                ['despesa_id' => $mine, 'valor_compra' => 10.0, 'valor_venda' => 999.0],
                ['despesa_id' => $new, 'valor_compra' => 55.0, 'valor_venda' => null],
            ],
            $this->items($quotation, 'despesa_id', 'valor_compra', 'valor_venda'),
        );
    }

    public function test_changing_only_texts_does_not_touch_the_expenses_and_records_the_history(): void
    {
        $expense = $this->expense();
        $this->carrierMatrix($expense);
        $quotation = $this->imported();
        DB::table('cotacao_impo_item')->update(['valor_compra' => 1]);

        $this->update($quotation, ['fatura' => 'PO-9', 'transit_time' => 45]);

        $this->assertSame([['valor_compra' => 1.0]], $this->items($quotation, 'valor_compra'));
        $this->assertSame(
            [['fatura', null, 'PO-9'], ['transit_time', '30', '45']],
            DB::table('rastreabilidade_alteracao')->where('tabela', 'cotacao_impo')->whereIn('campo', ['fatura', 'transit_time'])->orderBy('campo')->get()
                ->map(fn (object $row) => [$row->campo, $row->valor_antigo, $row->valor_novo])->all(),
        );
        $this->assertDatabaseMissing('rastreabilidade_alteracao', ['tabela' => 'cotacao_impo', 'campo' => 'incoterm_id']);
    }

    public function test_a_new_destination_port_reimports_the_broker_and_the_carrier_matrices(): void
    {
        $quotation = $this->imported();
        $port = DB::table('porto')->insertGetId(['nome' => 'Itajaí', 'uncode' => 'BRITJ', 'tipo' => 'p', 'ref_pais' => 3]);
        $carrierPort = DB::table('cmn_armador_porto')->insertGetId(['ref_armador' => $this->carrier, 'ref_porto' => $port]);
        $brokerPort = DB::table('despachante_porto')->insertGetId(['id_despachante' => 1, 'id_porto' => $port]);
        $ofCarrier = $this->expense('THC');
        $this->carrierMatrix($ofCarrier, ['ref_armador_porto' => $carrierPort]);
        $ofBroker = $this->expense('Despacho');
        $this->brokerMatrix($ofBroker, ['ref_despachante_porto' => $brokerPort]);
        $ofClient = $this->expense('Handling');
        $this->personMatrix($this->client, $ofClient);

        $this->update($quotation, ['porto_destino_id' => $port]);

        $this->assertSame([['despesa_id' => $ofCarrier], ['despesa_id' => $ofBroker]], $this->items($quotation, 'despesa_id'));
    }

    public function test_a_new_equipment_imports_every_matrix(): void
    {
        $this->carrierMatrix($this->expense());
        $quotation = $this->imported();
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);

        $this->update($quotation, ['equipamentos' => [$this->row($this->equipment), $this->row($dry, 3)]]);

        $this->assertSame(
            [[$this->equipment, 1], [$dry, 3]],
            DB::table('cotacao_impo_container')->orderBy('tipo_container_id')->get()->map(fn (object $row) => [$row->tipo_container_id, $row->quantidade])->all(),
        );
        $this->assertEqualsCanonicalizing([$this->equipment, $dry], array_column($this->items($quotation, 'tipo_container_id'), 'tipo_container_id'));
    }

    public function test_removing_an_equipment_deletes_only_its_expenses(): void
    {
        $this->carrierMatrix($this->expense());
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $quotation = $this->imported();
        $this->update($quotation, ['equipamentos' => [$this->row($this->equipment), $this->row($dry)]]);
        DB::table('cotacao_impo_item')->insert(['cotacao_impo_id' => $quotation->getKey(), 'despesa_id' => $this->expense('Avulsa'), 'moeda_compra_id' => 1, 'tipo_cobranca' => 'c']);

        $this->update($quotation, ['equipamentos' => [$this->row($dry)]]);

        $this->assertSame([['tipo_container_id' => $dry], ['tipo_container_id' => null]], $this->items($quotation, 'tipo_container_id'));
        $this->assertSame([$dry], DB::table('cotacao_impo_container')->pluck('tipo_container_id')->all());
    }

    public function test_marking_imo_reimports_the_carrier_value_and_records_the_history(): void
    {
        $this->carrierMatrix($this->expense(), ['expense_value' => 100, 'imo_value' => 180]);
        $quotation = $this->imported();

        $this->update($quotation, ['equipamentos' => [$this->row($this->equipment, 2, true)]]);

        $this->assertSame([['valor_compra' => 180.0]], $this->items($quotation, 'valor_compra'));
        $this->assertSame(
            [['flag_imo', '0', '1'], ['quantidade', '1', '2']],
            DB::table('rastreabilidade_alteracao')->where('tabela', 'cotacao_impo_container')->orderBy('campo')->get()
                ->map(fn (object $row) => [$row->campo, $row->valor_antigo, $row->valor_novo])->all(),
        );
    }

    public function test_an_old_quotation_saves_the_equipment_of_its_expenses_without_reimporting(): void
    {
        $quotation = $this->quotation();
        $this->carrierMatrix($this->expense(), ['expense_value' => 100]);
        DB::table('cotacao_impo_item')->insert(['cotacao_impo_id' => $quotation->getKey(), 'despesa_id' => $this->expense('Antiga'), 'moeda_compra_id' => 1, 'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c', 'valor_compra' => 7]);

        $this->update($quotation, ['vendedor_id' => 5, 'transbordo' => 'DIRETO', 'frequencia' => 'Semanal', 'equipamentos' => [$this->row($this->equipment)]]);

        $this->assertSame([['valor_compra' => 7.0]], $this->items($quotation, 'valor_compra'));
        $this->assertDatabaseCount('cotacao_impo_container', 1);
    }

    #[TestWith(['ctr_blacklist', 'O cliente selecionado está na blacklist do sistema!'])]
    #[TestWith(['ctt_agente', 'É necessário informar o contato do Agente!'])]
    public function test_refuses_a_new_client_that_the_creation_would_refuse(string $flag, string $message): void
    {
        $quotation = $this->imported();
        $client = DB::table('pessoa')->insertGetId(['nome' => 'Outra', $flag => 1]);

        try {
            $this->update($quotation, ['pessoa_id' => $client]);
            $this->fail('A troca de cliente deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame($this->client, $quotation->fresh()->pessoa_id);
    }

    public function test_keeps_the_saved_carrier_that_left_the_client_list_but_refuses_changing_to_another_outside_it(): void
    {
        $quotation = $this->imported();
        $allowed = DB::table('armador')->insertGetId(['nome' => 'ONE']);
        DB::table('pessoa_armador')->insert(['pessoa_id' => $this->client, 'armador_id' => $allowed]);
        $other = DB::table('armador')->insertGetId(['nome' => 'ZIM']);

        $this->update($quotation, ['transit_time' => 50]);
        $this->assertSame(50, $quotation->fresh()->transit_time);

        $this->expectExceptionMessage('O armador selecionado não está permitido para o cliente.');
        $this->update($quotation, ['armador_id' => $other]);
    }

    private function imported(): CotacaoImpo
    {
        $quotation = $this->quotation();
        DB::table('cotacao_impo')->where('cotacao_impo_id', $quotation->getKey())
            ->update(['vendedor_id' => 5, 'transbordo' => 'DIRETO', 'frequencia' => 'Semanal']);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 1]);
        app(ImportMatrixValues::class)($quotation, $this->equipment);

        return $quotation->fresh();
    }

    /** @param  array<string, mixed>  $changes */
    private function update(CotacaoImpo $quotation, array $changes): void
    {
        $current = $quotation->fresh();

        app(UpdateQuotation::class)($current, $changes + $current->getAttributes(), $this->author);
    }

    /** @return array{tipo_container_id: int, quantidade: int, flag_imo: bool} */
    private function row(int $equipment, int $quantity = 1, bool $imo = false): array
    {
        return ['tipo_container_id' => $equipment, 'quantidade' => $quantity, 'flag_imo' => $imo];
    }
}
