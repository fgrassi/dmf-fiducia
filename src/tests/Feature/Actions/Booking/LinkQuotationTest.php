<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Quotation\LinkQuotation;
use App\Actions\Booking\Quotation\UnlinkExportQuotation;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class LinkQuotationTest extends TestCase
{
    use LegacySchema;

    private const FCL_20 = 5;

    private const FCL_40 = 6;

    private const PER_PROCESS = 10;

    private const WEIGHT = 11;

    private User $user;

    private int $santos;

    private int $itajai;

    private int $shanghai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 10:00');
        $this->user = User::find($this->row('usuario', ['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking', 'fone' => '51 1111']));
        $this->santos = $this->row('porto', ['nome' => 'SANTOS', 'uncode' => 'BRSSZ', 'tipo' => 'p']);
        $this->itajai = $this->row('porto', ['nome' => 'ITAJAI', 'uncode' => 'BRITJ', 'tipo' => 'p', 'despachante_id' => 33]);
        $this->shanghai = $this->row('porto', ['nome' => 'SHANGHAI', 'uncode' => 'CNSHA', 'tipo' => 'p']);
        DB::table('fin_expenses')->insert([
            ['id' => self::PER_PROCESS, 'name' => 'Processo', 'ref_unity' => 5],
            ['id' => self::WEIGHT, 'name' => 'Frete W/M', 'ref_unity' => 3],
        ]);
    }

    public function test_the_maritime_import_takes_the_quotation_data_and_recreates_every_expense(): void
    {
        $booking = $this->booking('i', 'm', ['porto_destino_id' => $this->itajai, 'despachante_dmf_id' => 7, 'armador_id' => 1, 'coloader_id' => 2, 'via' => 'Antiga <b>']);
        $this->goods($booking, self::FCL_20);
        $this->expense($booking, ['ref_expense' => 999]);
        $quotation = $this->importQuotation(['porto_destino_id' => $this->itajai, 'armador_id' => 4, 'agente_id' => 50, 'free_time' => 21, 'validade_max' => '2026-12-31', 'transbordo' => 'Direto', 'incoterm_id' => 3, 'vendedor_id' => 8]);
        $this->item('cotacao_impo_item', ['cotacao_impo_id' => $quotation, 'despesa_id' => self::PER_PROCESS, 'valor_compra' => 100, 'valor_venda' => 150, 'compra_minimo' => 20, 'venda_minimo' => 30, 'tipo_cobranca' => 'p']);
        $this->item('cotacao_impo_item', ['cotacao_impo_id' => $quotation, 'despesa_id' => self::WEIGHT, 'tipo_container_id' => self::FCL_40, 'compra_minimo' => 20, 'venda_minimo' => 30]);

        $this->link($booking, $quotation);

        $booking->refresh();
        $this->assertEquals(
            [$quotation, 4, null, 50, 21, '2026-12-31', 8, 'Direto', 3, 33],
            [$booking->cotacao_impo_id, $booking->armador_id, $booking->coloader_id, $booking->pessoa_id_representante, $booking->free_time, substr($booking->data_validade, 0, 10), $booking->vendedor_id, $booking->via, $booking->incoterm_id, $booking->despachante_dmf_id],
        );
        $this->assertSame([self::PER_PROCESS, self::WEIGHT], FinExpensesValues::orderBy('id')->pluck('ref_expense')->all());
        [$process, $weight] = FinExpensesValues::orderBy('id')->get();
        // O container que a reserva não tem entra sem equipamento, e o mínimo só vale por peso/medida.
        $this->assertEquals([100, 150, 'p', null, null, $this->user->getKey()], [$process->buying_rate, $process->selling_rate, $process->billing, $process->br_min, $process->sr_min, $process->created_by]);
        $this->assertEquals([null, 20, 30], [$weight->ref_equipment, $weight->br_min, $weight->sr_min]);
        $history = DB::table('rastreamento')->where('assunto', 'Cotação Vinculada à Reserva')->first();
        $this->assertStringContainsString('Transbordo: Antiga &lt;b&gt;', $history->historico);
        $this->assertStringContainsString('à cotação REF-1 ', $history->historico);
        $this->assertNull($history->justificativa);
    }

    public function test_a_maritime_import_with_another_port_needs_a_justification(): void
    {
        $booking = $this->booking('i', 'm', ['porto_destino_id' => $this->santos]);
        $quotation = $this->importQuotation(['porto_destino_id' => $this->itajai]);

        try {
            $this->link($booking, $quotation);
            $this->fail('Deveria pedir justificativa.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('informe a justificativa', $e->getMessage());
        }
        $this->assertStringContainsString('Porto de destino: cotação ITAJAI', app(LinkQuotation::class)->portDifference($booking, $quotation));

        $this->link($booking, $quotation, 'Mudou o destino');

        $this->assertEquals($this->itajai, $booking->fresh()->porto_destino_id);
        $this->assertSame('Mudou o destino', DB::table('rastreamento')->value('justificativa'));
    }

    public function test_a_destination_without_a_default_broker_keeps_the_booking_broker(): void
    {
        $booking = $this->booking('i', 'm', ['despachante_dmf_id' => 7]);

        $this->link($booking, $this->importQuotation());

        $this->assertEquals(7, $booking->fresh()->despachante_dmf_id);
    }

    public function test_the_air_import_recreates_only_the_containers_of_the_booking(): void
    {
        $booking = $this->booking('i', 'a');
        $this->goods($booking, self::FCL_20);
        $this->expense($booking, ['ref_expense' => 999]);
        $quotation = $this->row('cotacao_impo_aereo', ['referencia' => 'AIR-1', 'porto_origem_id' => $this->shanghai, 'porto_destino_id' => $this->santos, 'cia_aerea_id' => 6, 'rota' => 'MIA', 'validade' => '2026-12-01', 'agente_id' => 50, 'pessoa_id' => 1, 'incoterm_id' => 1]);
        $this->item('cotacao_impo_aereo_item', ['cotacao_impo_aereo_id' => $quotation, 'despesa_id' => self::PER_PROCESS, 'tipo_container_id' => self::FCL_20]);
        $this->item('cotacao_impo_aereo_item', ['cotacao_impo_aereo_id' => $quotation, 'despesa_id' => self::WEIGHT, 'tipo_container_id' => self::FCL_40]);

        $this->link($booking, $quotation);

        $booking->refresh();
        $this->assertEquals([6, 'MIA', 50], [$booking->ref_cia_aerea, $booking->via, $booking->pessoa_id_representante]);
        $this->assertSame([self::PER_PROCESS], FinExpensesValues::pluck('ref_expense')->all());
        $this->assertEquals(self::FCL_20, FinExpensesValues::value('ref_equipment'));
    }

    public function test_the_export_updates_the_different_expense_creates_the_missing_ones_and_keeps_the_identical(): void
    {
        $booking = $this->booking('e', 'm', ['free_time_detention' => 5]);
        $different = $this->expense($booking, ['ref_expense' => self::PER_PROCESS, 'buying_rate' => 1, 'selling_rate' => 2]);
        $identical = $this->expense($booking, ['ref_expense' => self::WEIGHT, 'buying_rate' => 40, 'selling_rate' => 60]);
        $kept = $this->expense($booking, ['ref_expense' => 999]);
        $quotation = $this->exportQuotation(['armador_id' => $this->row('armador', ['nome' => 'MSC', 'free_time_padrao' => 14]), 'validade' => '2026-12-15', 'free_time_destino' => 7]);
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => self::PER_PROCESS, 'valor_compra' => 100, 'valor_venda' => 150, 'all_in' => '1']);
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => self::WEIGHT, 'valor_compra' => 40, 'valor_venda' => 60]);
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => 1916, 'valor_compra' => 8, 'valor_venda' => 9]);
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => 12, 'tipo_container_id' => self::FCL_40, 'valor_compra' => 70]);

        $this->link($booking, $quotation);

        $booking->refresh();
        $this->assertEquals([14, '2026-12-15', 7, 'Ana Souza', '51 1111'], [$booking->free_time_detention, substr($booking->data_validade, 0, 10), $booking->free_time, $booking->de, $booking->de_fone]);
        $this->assertEquals([100, 150, '1', 1], [$different->fresh()->buying_rate, $different->fresh()->selling_rate, $different->fresh()->all_in, $different->fresh()->updated_by]);
        $this->assertNull($identical->fresh()->updated_by);
        $this->assertNotNull($kept->fresh());
        $this->assertSame(4, FinExpensesValues::count());
        $hidden = FinExpensesValues::where('ref_expense', 1916)->sole();
        $this->assertEquals([null, 'p', '1'], [$hidden->selling_rate, $hidden->billing, $hidden->ctrl3]);
        $this->assertSame(1, (int) DB::table('cotacao_expo')->where('cotacao_expo_id', $quotation)->value('status'));
    }

    public function test_the_export_keeps_what_the_financial_link_locks_and_skips_an_expense_with_nothing_editable(): void
    {
        $booking = $this->booking('e', 'm');
        $inOrder = $this->expense($booking, ['ref_expense' => self::PER_PROCESS, 'buying_rate' => 1, 'ref_currency_br' => 2, 'selling_rate' => 2]);
        DB::table('ordem_pagamento_item')->insert(['ordem_pagamento_id' => 1, 'ref_expense' => $inOrder->getKey(), 'ref_currency' => 1, 'created_at' => '2026-11-01']);
        $locked = $this->expense($booking, ['ref_expense' => self::WEIGHT, 'buying_rate' => 3, 'selling_rate' => 4]);
        DB::table('ta_baixa')->insert(['fin_expenses_values_id' => $locked->getKey(), 'embarque_id' => $booking->getKey(), 'valor_ta' => 1, 'taxa' => 1, 'valor_pago' => 1, 'data_pagamento' => '2026-11-01']);
        DB::table('capa_processo_receita_item')->insert(['capa_processo_id' => 1, 'fin_expenses_values_id' => $locked->getKey(), 'nome' => 'x', 'valor' => 1]);
        $quotation = $this->exportQuotation();
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => self::PER_PROCESS, 'valor_compra' => 100, 'valor_venda' => 150]);
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => self::WEIGHT, 'valor_compra' => 40, 'valor_venda' => 60]);

        $this->link($booking, $quotation);

        $this->assertEquals([1, 2, 150], [$inOrder->fresh()->buying_rate, $inOrder->fresh()->ref_currency_br, $inOrder->fresh()->selling_rate]);
        $this->assertEquals([3, 4, null], [$locked->fresh()->buying_rate, $locked->fresh()->selling_rate, $locked->fresh()->updated_by]);
    }

    public function test_the_export_refuses_another_origin_port(): void
    {
        $booking = $this->booking('e', 'm');
        $quotation = $this->exportQuotation(['porto_origem_id' => $this->itajai]);

        $this->expectExceptionMessage('porto de origem da cotação é diferente');

        $this->link($booking, $quotation, 'não adianta justificar');
    }

    public function test_unlinking_keeps_the_expenses_and_returns_the_old_quotation_to_created(): void
    {
        $booking = $this->booking('e', 'm');
        $quotation = $this->exportQuotation();
        $this->item('cotacao_expo_item', ['cotacao_expo_id' => $quotation, 'despesa_id' => self::PER_PROCESS]);
        $this->link($booking, $quotation);

        app(UnlinkExportQuotation::class)($booking->fresh(), $this->user);

        $this->assertNull($booking->fresh()->cotacao_expo_id);
        $this->assertSame(1, FinExpensesValues::count());
        $this->assertSame(0, (int) DB::table('cotacao_expo')->where('cotacao_expo_id', $quotation)->value('status'));
        $this->assertDatabaseHas('rastreamento', ['assunto' => 'Cotação desvinculada à Reserva']);
    }

    public function test_changing_the_export_quotation_updates_both_statuses(): void
    {
        $booking = $this->booking('e', 'm');
        [$first, $second] = [$this->exportQuotation(), $this->exportQuotation()];
        $this->link($booking, $first);

        $this->link($booking->fresh(), $second);

        $this->assertSame([0, 1], DB::table('cotacao_expo')->orderBy('cotacao_expo_id')->pluck('status')->map(fn ($status) => (int) $status)->all());
    }

    #[DataProvider('refused')]
    public function test_refuses_a_booking_that_cannot_take_a_quotation(array $columns, string $credentials, bool $charged): void
    {
        $booking = $this->booking('i', 'm', $columns);
        $this->expense($booking);
        $quotation = $this->importQuotation();
        $charged && $this->row('fin_charges', ['ref_booking' => $booking->getKey(), 'ref_type' => 1, 'created_at' => '2026-11-30']);
        DB::table('usuario')->update(['credentials' => $credentials]);

        try {
            app(LinkQuotation::class)($booking, $quotation, $this->user->refresh());
            $this->fail('Deveria recusar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não aceita vínculo', $e->getMessage());
        }

        $this->assertSame(1, FinExpensesValues::count());
    }

    public static function refused(): array
    {
        return [
            'com cobrança' => [[], 'booking', true],
            'cancelada' => [['finalizado' => 'c'], 'booking', false],
            'outra operação' => [[], 'booking,export', false],
            'seguro' => [['tipo_embarque' => 's'], 'booking', false],
        ];
    }

    private function link(Embarque $booking, int $quotation, ?string $justification = null): void
    {
        app(LinkQuotation::class)($booking, $quotation, $this->user, $justification);
    }

    private function booking(string $operation, string $mode, array $columns = []): Embarque
    {
        return Embarque::find($this->row('embarque', ['booking' => 'BKG', 'impor_expor' => $operation, 'tipo_embarque' => $mode, 'porto_origem_id' => $this->shanghai, 'porto_destino_id' => $this->santos, ...$columns]));
    }

    private function importQuotation(array $columns = []): int
    {
        return $this->row('cotacao_impo', ['referencia' => 'REF-1', 'pessoa_id' => 1, 'porto_origem_id' => $this->shanghai, 'porto_destino_id' => $this->santos, 'incoterm_id' => 1, ...$columns]);
    }

    private function exportQuotation(array $columns = []): int
    {
        return $this->row('cotacao_expo', ['pessoa_id' => 1, 'porto_origem_id' => $this->shanghai, 'porto_destino_id' => $this->santos, 'created_by' => $this->user->getKey(), 'created_at' => '2026-11-01', 'validade' => '2026-12-01', 'status' => 0, ...$columns]);
    }

    private function goods(Embarque $booking, int $container): void
    {
        $this->row('mercadoria', ['embarque_id' => $booking->getKey(), 'tipo_container_id' => $container]);
    }

    private function expense(Embarque $booking, array $columns = []): FinExpensesValues
    {
        return FinExpensesValues::find($this->row('fin_expenses_values', ['ref_embarque' => $booking->getKey(), 'ref_expense' => 500, ...$columns]));
    }

    private function item(string $table, array $columns): void
    {
        $this->row($table, ['moeda_compra_id' => 1, ...$columns]);
    }

    /** As colunas obrigatórias que o teste não usa recebem zero. */
    private function row(string $table, array $values): int
    {
        $required = collect(DB::select("pragma table_info({$table})"))
            ->filter(fn (object $column) => $column->notnull && $column->dflt_value === null && ! $column->pk)
            ->mapWithKeys(fn (object $column) => [$column->name => 0]);

        return DB::table($table)->insertGetId([...$required->all(), ...$values]);
    }
}
