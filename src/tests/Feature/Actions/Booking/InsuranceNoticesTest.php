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

    public function test_without_insurance_lists_import_bookings_with_the_scheduled_booking_sent_in_the_last_week(): void
    {
        $this->booking(1, 'ZETA', ['cliente_id' => 1, 'saida_prevista' => '2026-11-20', 'chegada_prevista' => '2026-12-20']);
        $this->booking(2, 'ALFA', ['cliente_id' => 2]);
        $this->booking(3, 'INSURED', ['insurance' => 's']);
        $this->booking(4, 'CIF', ['incoterm_id' => 10]);
        $this->booking(5, 'CIP', ['incoterm_id' => 11]);
        $this->booking(6, 'ARRIVED', ['chegada_efetiva' => '2026-11-01']);
        $this->booking(7, 'EXPORT', ['impor_expor' => 'e']);
        $this->booking(8, 'OLD-TRACKING');
        $this->booking(9, 'OTHER-PHRASE');
        $this->booking(10, 'CLOSED', ['finalizado' => 's']);
        foreach ([1, 3, 4, 5, 6, 7, 10] as $id) {
            $this->tracking($id, 27, '2026-11-09');
        }
        $this->tracking(2, 28, '2026-11-02');
        $this->tracking(8, 27, '2026-11-01');
        $this->tracking(9, 30, '2026-11-09');

        $this->assertSame(2, app(InsuranceNotices::class)->withoutInsurance());
        $this->assertSame(['[Aviso] Relação de Embarques sem seguro contratado'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<th>Reserva</th><th>Cliente</th><th>Incoterm</th><th>Saída Prevista</th><th>Chegada Prevista</th>', $this->sentHtml());
        $this->assertStringContainsString('<td>ALFA</td><td>Alfa</td><td>FOB</td>', $this->sentHtml());
        $this->assertStringContainsString('<td>ZETA</td><td>Zeta &lt;Z&gt;</td><td>FOB</td><td>20/11/2026</td><td>20/12/2026</td>', $this->sentHtml());
        $this->assertLessThan(strpos($this->sentHtml(), '>ZETA<'), strpos($this->sentHtml(), '>ALFA<'));
        foreach (['INSURED', 'CIF', 'CIP', 'ARRIVED', 'EXPORT', 'OLD-TRACKING', 'OTHER-PHRASE', 'CLOSED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_missing_policy_lists_exports_with_insurance_expense_and_draft_deadline_today_without_a_policy_file(): void
    {
        $this->booking(1, 'NO-POLICY', ['impor_expor' => 'e', 'dead_line_draft_armador' => '2026-11-09 15:30:00', 'saida_prevista' => '2026-11-20']);
        $this->booking(2, 'WITH-POLICY', ['impor_expor' => 'e', 'dead_line_draft_armador' => '2026-11-09']);
        $this->booking(3, 'OTHER-DAY', ['impor_expor' => 'e', 'dead_line_draft_armador' => '2026-11-10']);
        $this->booking(4, 'OTHER-EXPENSE', ['impor_expor' => 'e', 'dead_line_draft_armador' => '2026-11-09']);
        $this->booking(5, 'IMPORT', ['dead_line_draft_armador' => '2026-11-09']);
        $this->booking(6, 'CANCELED', ['impor_expor' => 'e', 'dead_line_draft_armador' => '2026-11-09', 'finalizado' => 'c']);
        foreach ([1 => 404, 2 => 595, 3 => 79, 4 => 1, 5 => 79, 6 => 79] as $id => $expense) {
            DB::table('fin_expenses_values')->insert(['ref_embarque' => $id, 'ref_expense' => $expense]);
        }
        DB::table('emb_embarque_files')->insert([
            ['ref_embarque' => 2, 'ref_file' => 1, 'ref_file_type' => 58],
            ['ref_embarque' => 1, 'ref_file' => 2, 'ref_file_type' => 3],
        ]);

        $this->assertSame(1, app(InsuranceNotices::class)->missingPolicy());
        $this->assertSame(['[Aviso] Embarques sem Apólice de Seguro Cadastradas'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>NO-POLICY</td><td>Zeta &lt;Z&gt;</td><td>20/11/2026</td>', $this->sentHtml());
        foreach (['WITH-POLICY', 'OTHER-DAY', 'OTHER-EXPENSE', 'IMPORT', 'CANCELED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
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

    private function tracking(int $bookingId, int $phrase, string $date): void
    {
        DB::table('transborda')->insert(['embarque_id' => $bookingId, 'ref_frase_transborda' => $phrase, 'data_reg' => $date, 'descr' => 'x']);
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
