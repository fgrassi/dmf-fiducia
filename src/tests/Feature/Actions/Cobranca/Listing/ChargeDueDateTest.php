<?php

namespace Tests\Feature\Actions\Cobranca\Listing;

use App\Actions\Cobranca\Listing\ChargeDueDate;
use App\Models\FinCharges;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ChargeDueDateTest extends TestCase
{
    use LegacySchema;

    public function test_counts_client_term_from_creation_day_as_day_one(): void
    {
        $charge = $this->charge(term: ['prazo_exp' => 10]);

        $this->assertSame('2026-10-10', app(ChargeDueDate::class)->final($charge)->toDateString());
    }

    public function test_keeps_due_date_edited_away_from_creation_day(): void
    {
        $charge = $this->charge(term: ['prazo_exp' => 10], due: '2026-11-20');

        $this->assertSame('2026-11-20', app(ChargeDueDate::class)->final($charge)->toDateString());
    }

    private function charge(?array $term, string $operation = 'e', string $due = '2026-10-01'): FinCharges
    {
        DB::table('pessoa')->insert(['pessoa_id' => 100, 'nome' => 'ACME']);
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG1', 'impor_expor' => $operation, 'cliente_id' => 100]);

        if ($term !== null) {
            DB::table('fin_clients_boleto')->insert(['ref_client' => 100, ...$term]);
        }

        $id = DB::table('fin_charges')->insertGetId(['ref_type' => 1, 'ref_booking' => 10, 'created_at' => '2026-10-01', 'due_date' => $due]);

        return FinCharges::find($id);
    }
}
