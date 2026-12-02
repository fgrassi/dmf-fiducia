<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\DeleteQuotation;
use App\Actions\CotacaoExpo\DuplicateQuotation;
use App\Actions\CotacaoExpo\FinishQuotation;
use App\Actions\CotacaoExpo\RegisterFollowUp;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationLifecycleTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private CotacaoExpo $quotation;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1]));
        DB::table('usuario')->insert(['usuario_id' => 99, 'nome' => 'Original', 'login' => 'orig', 'senha' => 'x', 'status' => 1]);
        $this->quotation = CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'produto_id' => $this->product,
            'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'transit_time' => 30, 'transbordo' => 'DIRETO',
            'frequencia' => 'Semanal', 'validade' => '2026-12-31', 'observacao' => 'Texto', 'peso' => 1.5, 'status' => CotacaoExpo::ASSOCIATED,
            'destino_final_id' => 5, 'mostra_armador' => 1, 'created_at' => '2026-10-01 10:00:00', 'created_by' => 99,
        ]));
    }

    public function test_duplicating_copies_header_expenses_and_equipment_as_they_are_with_a_new_date_author_and_status(): void
    {
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $this->quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 3]);
        $expense = $this->expense();
        $this->originMatrix($expense, ['expense_value' => 999]);
        DB::table('cotacao_expo_item')->insert(['cotacao_expo_id' => $this->quotation->getKey(), 'despesa_id' => $expense, 'moeda_compra_id' => self::USD, 'valor_compra' => 100, 'valor_venda' => 130, 'moeda_venda_id' => self::USD, 'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'p', 'local' => 1, 'all_in' => 1]);

        $copy = app(DuplicateQuotation::class)($this->quotation, $this->user->getKey());

        $this->assertNotSame($this->quotation->getKey(), $copy->getKey());
        $saved = DB::table('cotacao_expo')->where('cotacao_expo_id', $copy->getKey())->first();
        $this->assertEquals(
            ['created_by' => $this->user->getKey(), 'created_at' => '2026-11-18 12:00:00', 'status' => 0, 'destino_final_id' => null, 'observacao' => 'Texto', 'peso' => 1.5, 'mostra_armador' => 1, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier],
            collect((array) $saved)->only(['created_by', 'created_at', 'status', 'destino_final_id', 'observacao', 'peso', 'mostra_armador', 'vendedor_id', 'armador_id'])->all(),
        );
        // sem importar a matriz de novo: o valor é o da original, não o da matriz
        $this->assertEquals(
            [['valor_compra' => 100, 'valor_venda' => 130, 'all_in' => 1, 'local' => 1]],
            DB::table('cotacao_expo_item')->where('cotacao_expo_id', $copy->getKey())->get(['valor_compra', 'valor_venda', 'all_in', 'local'])->map(fn ($row) => (array) $row)->all(),
        );
        $this->assertEquals([[$this->equipment, 3]], DB::table('cotacao_expo_container')->where('cotacao_expo_id', $copy->getKey())->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all());
        // a original não muda
        $this->assertSame([CotacaoExpo::ASSOCIATED, 5, 99], [$this->quotation->fresh()->status, $this->quotation->fresh()->destino_final_id, $this->quotation->fresh()->created_by]);
    }

    public function test_the_copy_can_keep_the_author_of_the_original_and_drops_a_deleted_seller(): void
    {
        DB::table('vendedor')->where('vendedor_id', $this->seller)->update(['deleted_at' => '2026-01-01']);

        $copy = app(DuplicateQuotation::class)($this->quotation, 99);

        $this->assertSame([99, null], [$copy->fresh()->created_by, $copy->fresh()->vendedor_id]);
    }

    public function test_an_old_quotation_without_equipment_rows_gives_the_copy_the_ones_of_its_expenses_and_stays_as_it_was(): void
    {
        DB::table('cotacao_expo_item')->insert(['cotacao_expo_id' => $this->quotation->getKey(), 'despesa_id' => $this->expense(), 'moeda_compra_id' => self::USD, 'tipo_container_id' => $this->equipment]);

        $copy = app(DuplicateQuotation::class)($this->quotation, $this->user->getKey());

        $this->assertEquals([[$this->equipment, 1]], DB::table('cotacao_expo_container')->where('cotacao_expo_id', $copy->getKey())->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all());
        $this->assertDatabaseMissing('cotacao_expo_container', ['cotacao_expo_id' => $this->quotation->getKey()]);
    }

    public function test_deleting_takes_the_expenses_and_equipment_with_it(): void
    {
        $other = app(DuplicateQuotation::class)($this->quotation, 99);
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $this->quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 1]);
        DB::table('cotacao_expo_item')->insert(['cotacao_expo_id' => $this->quotation->getKey(), 'despesa_id' => $this->expense(), 'moeda_compra_id' => self::USD]);
        DB::table('cotacao_expo_item')->insert(['cotacao_expo_id' => $other->getKey(), 'despesa_id' => $this->expense('Other'), 'moeda_compra_id' => self::USD]);

        app(DeleteQuotation::class)($this->quotation);

        $this->assertDatabaseMissing('cotacao_expo', ['cotacao_expo_id' => $this->quotation->getKey()]);
        $this->assertDatabaseCount('cotacao_expo_item', 1);
        $this->assertDatabaseCount('cotacao_expo_container', 0);
        $this->assertDatabaseHas('cotacao_expo', ['cotacao_expo_id' => $other->getKey()]);
    }

    public function test_a_quotation_with_a_booking_is_not_deleted(): void
    {
        DB::table('embarque')->insert(['cotacao_expo_id' => $this->quotation->getKey()]);

        $this->assertRefused(fn () => app(DeleteQuotation::class)($this->quotation), 'A cotação está ligada a uma reserva e não pode ser excluída!');
        $this->assertDatabaseHas('cotacao_expo', ['cotacao_expo_id' => $this->quotation->getKey()]);
    }

    public function test_finishing_sets_the_status_and_records_the_client_follow_up(): void
    {
        DB::table('cotacao_expo')->update(['status' => CotacaoExpo::CREATED]);

        app(FinishQuotation::class)($this->quotation->fresh(), '  Cliente fechou com outro  ', $this->user);

        $this->assertSame(CotacaoExpo::FINISHED, $this->quotation->fresh()->status);
        $this->assertEquals(
            ['ref_pessoa' => $this->client, 'ref_user' => $this->user->getKey(), 'tipo' => 'e', 'status' => 0, 'volume_embarques' => 0, 'abertura' => 0, 'data_ocorrencia' => '2026-11-18 00:00:00', 'created_at' => '2026-11-18 00:00:00', 'descr' => 'Cotação '.$this->quotation->referencia.' finalizada: Cliente fechou com outro'],
            collect((array) DB::table('cmn_client_fup')->sole())->except(['id', 'ref_prospect', 'nota_avaliacao'])->all(),
        );
    }

    public function test_only_a_created_quotation_with_a_justification_is_finished(): void
    {
        $this->assertRefused(fn () => app(FinishQuotation::class)($this->quotation, 'Motivo', $this->user), 'Esta cotação não pode ser finalizada.');

        DB::table('cotacao_expo')->update(['status' => CotacaoExpo::CREATED]);
        $this->assertRefused(fn () => app(FinishQuotation::class)($this->quotation->fresh(), '   ', $this->user), 'A justificativa é obrigatória.');

        $this->assertSame(CotacaoExpo::CREATED, $this->quotation->fresh()->status);
        $this->assertDatabaseCount('cmn_client_fup', 0);
    }

    public function test_a_follow_up_is_recorded_without_changing_the_status_and_needs_a_text(): void
    {
        app(RegisterFollowUp::class)($this->quotation, 'Liguei hoje', $this->user);

        $this->assertSame(CotacaoExpo::ASSOCIATED, $this->quotation->fresh()->status);
        $this->assertSame(['Follow up cotação '.$this->quotation->referencia.': Liguei hoje', 'e'], [DB::table('cmn_client_fup')->value('descr'), DB::table('cmn_client_fup')->value('tipo')]);
        $this->assertRefused(fn () => app(RegisterFollowUp::class)($this->quotation, ' ', $this->user), 'O follow up é obrigatório.');
        $this->assertDatabaseCount('cmn_client_fup', 1);
    }

    private function assertRefused(callable $run, string $message): void
    {
        try {
            $run();
            $this->fail('A ação deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
