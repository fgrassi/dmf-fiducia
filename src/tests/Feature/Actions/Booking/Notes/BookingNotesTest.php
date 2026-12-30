<?php

namespace Tests\Feature\Actions\Booking\Notes;

use App\Actions\Booking\Notes\ChangeNoteItems;
use App\Actions\Booking\Notes\CreateNote;
use App\Actions\Booking\Notes\UpdateNote;
use App\Enums\NoteType;
use App\Models\Embarque;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingNotesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-05 10:00');
        DB::table('fin_currencies_rates_values')->insert([['rate' => 5.10, 'ref_currency_rate' => 1, 'created_by' => 1, 'rate_date' => '2026-11-03'], ['rate' => 5.50, 'ref_currency_rate' => 1, 'created_by' => 1, 'rate_date' => '2026-11-04']]);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'US$']);
    }

    public function test_exw_expenses_stay_out_of_the_debit_profit_and_go_to_the_observations(): void
    {
        $booking = $this->booking();
        DB::table('fin_expenses_unities')->insert(['id' => 3, 'name' => 'Processo', 'acronym' => 'PR']);
        DB::table('fin_expenses')->insert(['id' => 20, 'name' => 'Inland', 'ref_unity' => 3]);
        $freight = $this->expense($booking, 10, 100, 160);
        $exw = $this->expense($booking, 20, 0, 90, ['flag_exw' => 1, 'ref_currency_sr' => 2]);

        $id = app(CreateNote::class)($booking, NoteType::Debit, [$freight, $exw], 7);

        $note = DB::table('fin_debit_notes')->find($id);
        $this->assertEquals([60.0, 90.0], [$note->gross_profit, $note->exw_expenses]);
        $this->assertSame("EXW EXPENSES:\n\rInland/PR: US$ 90,00 x 1,00 PR = US$ 90,00", $note->obs);
    }

    public function test_the_factor_is_the_bl_count_or_the_container_quantity(): void
    {
        $booking = $this->booking(['qtd_bl' => 2]);
        DB::table('fin_expenses_unities')->insert([['id' => 1, 'name' => 'BL', 'acronym' => 'BL'], ['id' => 2, 'name' => 'Container', 'acronym' => 'CNT']]);
        DB::table('fin_expenses')->insert([['id' => 30, 'name' => 'Doc', 'ref_unity' => 1], ['id' => 31, 'name' => 'THC', 'ref_unity' => 2]]);
        DB::table('mercadoria')->insert([['embarque_id' => $booking->getKey(), 'quantidade' => '2', 'tipo_container_id' => 5], ['embarque_id' => $booking->getKey(), 'quantidade' => '3', 'tipo_container_id' => 6]]);
        $perBl = $this->expense($booking, 30, 10, 20);
        $perContainer = $this->expense($booking, 31, 10, 20, ['ref_equipment' => 6]);
        $allContainers = $this->expense($booking, 31, 10, 20);

        $id = app(CreateNote::class)($booking, NoteType::Credit, [$perBl, $perContainer, $allContainers], 7);

        // (20-10)×2 + (20-10)×3 + (20-10)×5
        $this->assertEquals(100.0, DB::table('fin_credit_notes')->find($id)->gross_profit);
    }

    public function test_adding_and_removing_items_recalculates_and_rejects_foreign_or_repeated_expenses(): void
    {
        $booking = $this->booking();
        $first = $this->expense($booking, 10, 100, 160);
        $second = $this->expense($booking, 11, 50, 70);
        $foreign = $this->expense($this->booking(), 12, 1, 2);
        $id = app(CreateNote::class)($booking, NoteType::Credit, [$first], 7);

        app(ChangeNoteItems::class)->add(NoteType::Credit, $id, $second);
        $this->assertEquals([80.0, 40.0, 40.0], $this->amounts('fin_credit_notes', $id));

        app(ChangeNoteItems::class)->remove(NoteType::Credit, $id, $first);
        $this->assertEquals([20.0, 10.0, 10.0], $this->amounts('fin_credit_notes', $id));

        foreach ([$foreign => 'A despesa não pertence a esta reserva.', $second => 'Esta despesa já está na nota.'] as $expense => $message) {
            try {
                app(ChangeNoteItems::class)->add(NoteType::Credit, $id, $expense);
                $this->fail('A despesa deveria ter sido recusada.');
            } catch (DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_refuses_a_note_when_the_booking_has_no_agent(): void
    {
        $this->expectExceptionMessage('Não há agente cadastrado para esse embarque.');

        app(CreateNote::class)($this->booking(['pessoa_id_representante' => null]), NoteType::Debit, [], 7);
    }

    public function test_update_saves_the_values_and_puts_the_debit_back_on_the_current_agent(): void
    {
        $booking = $this->booking();
        $id = app(CreateNote::class)($booking, NoteType::Debit, [], 7);
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['pessoa_id_representante' => 56]);

        app(UpdateNote::class)(NoteType::Debit, $id, ['handling' => 12.5, 'obs' => 'ajustada'], 7);

        $note = DB::table('fin_debit_notes')->find($id);
        $this->assertEquals([12.5, 'ajustada', 56], [$note->handling, $note->obs, (int) $note->ref_agente]);
        $this->assertSame(['Atualizado: Debit Note', 'u', 7], $this->lastTracking());
    }

    /** @return list<float> lucro, devido à DMF e devido ao agente */
    private function amounts(string $table, int $id): array
    {
        $note = DB::table($table)->find($id);

        return [$note->gross_profit, $note->due_to_dmf, $note->due_to_dmf_agent];
    }

    /** @return array{string, string, int} */
    private function lastTracking(): array
    {
        $log = DB::table('rastreamento')->orderByDesc('id')->first();

        return [$log->assunto, $log->evento, (int) $log->created_by];
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId([...['booking' => 'EXP1', 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'pessoa_id_representante' => 55], ...$attributes]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function expense(Embarque $booking, int $expenseId, float $buying, float $selling, array $attributes = []): int
    {
        return DB::table('fin_expenses_values')->insertGetId([...['ref_embarque' => $booking->getKey(), 'ref_expense' => $expenseId, 'buying_rate' => $buying, 'selling_rate' => $selling, 'flag_exw' => 0], ...$attributes]);
    }
}
