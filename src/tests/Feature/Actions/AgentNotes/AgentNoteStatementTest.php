<?php

namespace Tests\Feature\Actions\AgentNotes;

use App\Actions\AgentNotes\AgentNoteLists;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentNoteStatementTest extends TestCase
{
    use LegacySchema;

    public function test_statement_splits_paid_notes_between_dmf_and_agent_with_the_pdf_rules(): void
    {
        $this->seedBase();
        $exportCredit = $this->note('fin_credit_notes', 'e', ['due_to_dmf_agent' => 10, 'due_to_cnee_agent' => 5, 'due_to_dmf' => 99]);
        $importCredit = $this->note('fin_credit_notes', 'i', ['due_to_dmf' => 20, 'due_to_cnee_agent' => 3, 'due_to_dmf_agent' => 99]);
        $importDebit = $this->note('fin_debit_notes', 'i', ['due_to_dmf_agent' => 7, 'due_to_dmf' => 99]);
        $exportDebit = $this->note('fin_debit_notes', 'e', ['due_to_dmf' => 4, 'handling' => 1, 'due_to_dmf_agent' => 99]);
        $this->note('fin_debit_notes', 'e', ['due_to_dmf' => 50, 'status_pagamento' => 0, 'data_pagamento' => null]);
        $this->note('fin_debit_notes', 'e', ['due_to_dmf' => 60, 'data_pagamento' => '2026-09-30']);
        $variedToAgent = $this->varied(['tipo_nota' => 1, 'impor_expor' => 'e', 'valor' => 11]);
        $courier = $this->varied(['tipo_nota' => 2, 'impor_expor' => 'i', 'shipper' => 'COURIER', 'valor' => 12]);
        $this->varied(['tipo_nota' => 2, 'impor_expor' => 'e', 'shipper' => 'COURRIER', 'valor' => 13]);

        $statement = app(AgentNoteLists::class)->statement(5, '2026-10-01', '2026-10-31');

        $this->assertEqualsCanonicalizing(["c_{$importCredit}", "d_{$exportDebit}", "v_{$courier}"], $statement['dmf']->keys()->all());
        $this->assertEqualsCanonicalizing(["c_{$exportCredit}", "d_{$importDebit}", "v_{$variedToAgent}"], $statement['agent']->keys()->all());
        $this->assertEqualsCanonicalizing([23.0, 5.0, 12.0], $statement['dmf']->pluck('valor')->map(fn ($value) => (float) $value)->all());
        $this->assertSame(['COU'], $statement['dmf']->where('tipo', 'v')->pluck('label')->all());
        $this->assertEqualsCanonicalizing([15.0, 7.0, 11.0], $statement['agent']->pluck('valor')->map(fn ($value) => (float) $value)->all());
    }

    private function seedBase(): void
    {
        DB::table('pessoa')->insertOrIgnore([['pessoa_id' => 5, 'nome' => 'Agente Um'], ['pessoa_id' => 7, 'nome' => 'Cliente Sete']]);
        DB::table('cmn_currencies')->insertOrIgnore(['id' => 2, 'name' => 'Dolar', 'symbol' => 'US$']);
        DB::table('embarque')->insertOrIgnore([
            ['embarque_id' => 10, 'booking' => 'BKG-I', 'impor_expor' => 'i', 'finalizado' => 'a', 'pessoa_id_cliente' => 7],
            ['embarque_id' => 11, 'booking' => 'BKG-E', 'impor_expor' => 'e', 'finalizado' => 'a', 'pessoa_id_cliente' => 7],
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function note(string $table, string $mode, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes + [
            'ref_embarque' => $mode === 'i' ? 10 : 11, 'ref_agente' => 5, 'created_at' => '2026-10-10 10:00:00', 'created_by' => 1,
            'moeda_id' => 2, 'status_pagamento' => 1, 'data_pagamento' => '2026-10-15',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function varied(array $attributes): int
    {
        return DB::table('fin_despesas_variadas')->insertGetId($attributes + [
            'agente_id' => 5, 'cmn_currencies_id' => 2, 'data_despesa' => '2026-10-02', 'invoice' => 'INV', 'shipper' => 'ACME',
            'status_pagamento' => 1, 'data_pagamento' => '2026-10-15',
        ]);
    }
}
