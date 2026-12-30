<?php

namespace Tests\Feature\Actions\AgentNotes;

use App\Actions\AgentNotes\AgentNotePayments;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentNotesActionsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('pessoa')->insert([['pessoa_id' => 5, 'nome' => 'Agente Um'], ['pessoa_id' => 7, 'nome' => 'Cliente Sete']]);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dolar', 'symbol' => 'US$']);
        DB::table('embarque')->insert([
            ['embarque_id' => 10, 'booking' => 'IMP', 'impor_expor' => 'i', 'finalizado' => 'a', 'pessoa_id_cliente' => 7],
            ['embarque_id' => 11, 'booking' => 'EXP', 'impor_expor' => 'e', 'finalizado' => 'a', 'pessoa_id_cliente' => 7],
            ['embarque_id' => 12, 'booking' => 'CAN', 'impor_expor' => 'e', 'finalizado' => 'c', 'pessoa_id_cliente' => 7],
        ]);
    }

    public function test_settle_refuses_an_empty_or_invalid_date(): void
    {
        $credit = $this->credit(10);

        foreach ([null, '', '31/02/2026'] as $date) {
            try {
                app(AgentNotePayments::class)->settle(["c_{$credit}"], $date);
                $this->fail('A baixa sem data válida deveria ser recusada.');
            } catch (DomainException) {
            }
        }

        $this->assertSame(0, (int) DB::table('fin_credit_notes')->value('status_pagamento'));
    }

    /** @param array<string, mixed> $attributes */
    private function credit(int $booking, array $attributes = []): int
    {
        return DB::table('fin_credit_notes')->insertGetId($attributes + [
            'ref_embarque' => $booking, 'ref_agente' => 5, 'created_at' => '2026-10-10 10:00:00', 'created_by' => 1, 'moeda_id' => 2,
            'due_to_dmf' => 1, 'due_to_dmf_agent' => 1, 'due_to_cnee_agent' => 1, 'status_pagamento' => 0,
        ]);
    }
}
