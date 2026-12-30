<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\InsuranceNotices;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class InsuranceNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Zeta <Z>'], ['pessoa_id' => 2, 'nome' => 'Alfa']]);
        DB::table('incoterm')->insert([['incoterm_id' => 1, 'nome' => 'FOB'], ['incoterm_id' => 10, 'nome' => 'CIF'], ['incoterm_id' => 11, 'nome' => 'CIP']]);
    }

    public function test_insurance_without_values_lists_insurance_bookings_whose_linked_booking_sails_within_seven_days(): void
    {
        $this->booking(1, 'MARITIME-SOON', ['impor_expor' => 'e', 'saida_prevista' => '2026-11-16']);
        $this->booking(2, 'MARITIME-LATE', ['saida_prevista' => '2026-11-17']);
        $this->booking(3, 'MARITIME-PAST', ['saida_prevista' => '2026-10-01']);
        $this->booking(4, 'INS-SOON', ['tipo_embarque' => 's', 'reserva_vinculada_id' => 1]);
        $this->booking(5, 'INS-LATE', ['tipo_embarque' => 's', 'reserva_vinculada_id' => 2]);
        $this->booking(6, 'INS-PAST', ['tipo_embarque' => 's', 'reserva_vinculada_id' => 3]);
        $this->booking(7, 'INS-VALUED', ['tipo_embarque' => 's', 'reserva_vinculada_id' => 1]);
        $this->booking(8, 'INS-CANCELED', ['tipo_embarque' => 's', 'reserva_vinculada_id' => 1, 'finalizado' => 'c']);
        $this->booking(9, 'INS-UNLINKED', ['tipo_embarque' => 's']);
        DB::table('fin_expenses_values')->insert(['ref_embarque' => 7, 'ref_expense' => 79]);

        $this->assertSame(2, app(InsuranceNotices::class)->insuranceWithoutValues());
        $this->assertSame(['[Aviso] Seguros sem valores'], $this->sentSubjects()->all());
        $this->assertSame(['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<th>Reserva Seguro</th><th>Nome Cliente</th><th>Reserva Maritimo</th><th>ETD</th>', $this->sentHtml());
        $this->assertStringContainsString('<td>INS-SOON</td><td>Zeta &lt;Z&gt;</td><td>MARITIME-SOON</td><td>16/11/2026</td></tr><tr><td>INS-PAST</td>', $this->sentHtml());
        foreach (['INS-LATE', 'INS-VALUED', 'INS-CANCELED', 'INS-UNLINKED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_sends_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(InsuranceNotices::class)->withoutInsurance());
        $this->assertSame(0, app(InsuranceNotices::class)->missingPolicy());
        $this->assertSame(0, app(InsuranceNotices::class)->insuranceWithoutValues());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'insurance' => 'n', 'incoterm_id' => 1, 'saida_prevista' => '2026-12-01', 'chegada_prevista' => '2026-12-30',
        ], ...$attributes]);
    }
}
