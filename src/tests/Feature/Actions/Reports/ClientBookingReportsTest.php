<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ClientBookingReports;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientBookingReportsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 5674, 'nome' => 'Benoit'], ['pessoa_id' => 3935, 'nome' => 'Oderich <S.A.>'], ['pessoa_id' => 1, 'nome' => 'Outro']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Shanghai']]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'MAERSK']);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40']);
    }

    public function test_benoit_monthly_report_lists_last_months_departures_on_the_first_day(): void
    {
        $this->travelTo('2026-12-02 08:00:00');
        $this->assertSame(0, app(ClientBookingReports::class)->benoitMonthly());
        $this->assertCount(0, $this->sentSubjects());

        $this->travelTo('2026-12-01 08:00:00');
        $this->booking(1, 5674, 'IN', ['saida_efetiva' => '2026-11-30', 'invoice' => 'INV-1']);
        $this->booking(2, 5674, 'OCTOBER', ['saida_efetiva' => '2026-10-31']);
        $this->booking(3, 5674, 'CANCELED', ['saida_efetiva' => '2026-11-10', 'finalizado' => 'c']);
        $this->booking(4, 5674, 'NOT-DEPARTED', ['saida_efetiva' => '2026-11-10'], departed: false);
        $this->booking(5, 1, 'OTHER', ['saida_efetiva' => '2026-11-10']);
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1]);

        $this->assertSame(1, app(ClientBookingReports::class)->benoitMonthly());

        $this->assertSame(['BENOIT - EMBARQUES CONFIRMADOS NOVEMBRO/2026'], $this->sentSubjects()->all());
        $this->assertSame(['jaqueline.almeida@benoit.com.br', 'importacao@dmflog.com.br', 'financeiro@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('período de 01/11/2026 a 30/11/2026', $html);
        $this->assertStringContainsString('INV-1', $html);
        $this->assertStringContainsString('30/11/2026', $html);
        $this->assertStringContainsString('<li>2*40&#039;HC</li>', $html);
        foreach (['OCTOBER', 'CANCELED', 'NOT-DEPARTED', 'OTHER'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_benoit_weekly_report_lists_departures_in_the_6_to_13_day_window_and_says_so_when_empty(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $this->assertSame(0, app(ClientBookingReports::class)->benoitWeekly());
        $this->assertStringContainsString('Nenhum registro encontrado.', $this->sentHtml());

        $this->booking(1, 5674, 'LATER', ['saida_prevista' => '2026-12-14']);
        $this->booking(2, 5674, 'FIRST', ['saida_prevista' => '2026-12-07']);
        $this->booking(3, 5674, 'TOO-SOON', ['saida_prevista' => '2026-12-06']);
        $this->booking(4, 5674, 'TOO-LATE', ['saida_prevista' => '2026-12-15']);

        $this->assertSame(2, app(ClientBookingReports::class)->benoitWeekly());

        $this->assertSame('BENOIT - EMBARQUES PREVISTOS: 07/12/2026 - 14/12/2026', $this->sentSubjects()->last());
        $html = $this->sentHtml();
        $this->assertLessThan(strpos($html, 'LATER'), strpos($html, 'FIRST'));
        $this->assertStringNotContainsString('TOO-', $html);
    }

    public function test_oderich_report_lists_imports_arriving_within_10_days_with_the_last_tracking(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $this->assertSame(0, app(ClientBookingReports::class)->oderichArrivals());
        $this->assertCount(0, $this->sentSubjects());

        $this->booking(1, 3935, 'SOON', ['chegada_prevista' => '2026-12-10', 'saida_efetiva' => '2026-11-01', 'invoice' => 'REF-1', 'armador_id' => 1]);
        $this->booking(2, 3935, 'NO-TRACKING', ['chegada_prevista' => '2026-12-05', 'saida_prevista' => '2026-11-20']);
        $this->booking(3, 3935, 'FAR', ['chegada_prevista' => '2026-12-12']);
        $this->booking(4, 3935, 'ARRIVED', ['chegada_prevista' => '2026-12-05', 'chegada_efetiva' => '2026-12-01']);
        $this->booking(5, 3935, 'EXPORT', ['chegada_prevista' => '2026-12-05', 'impor_expor' => 'e']);
        DB::table('transborda')->insert([
            ['embarque_id' => 1, 'data_reg' => '2026-11-20', 'descr' => 'Navio atracado <ok>'],
            ['embarque_id' => 1, 'data_reg' => '2026-11-28', 'descr' => 'INFORMAMOS QUE O CE MERCANTE REFERENTE A ...'],
        ]);

        $this->assertSame(2, app(ClientBookingReports::class)->oderichArrivals());

        $this->assertSame(['Embarques da Oderich Previstos para Chegar'], $this->sentSubjects()->all());
        $this->assertSame(['diego@dmflog.com.br', 'tracking@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Oderich &lt;S.A.&gt;', $html);
        $this->assertStringContainsString('01/11/2026 ✓', $html);
        $this->assertStringContainsString('20/11/2026', $html);
        $this->assertStringContainsString('Navio atracado &lt;ok&gt;', $html);
        $this->assertStringNotContainsString('CE MERCANTE', $html);
        $this->assertStringContainsString('20/11/2026', $html);
        foreach (['FAR', 'ARRIVED', 'EXPORT'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, int $client, string $booking, array $attributes = [], bool $departed = true): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => $client, 'pessoa_id_cliente' => $client, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'house_bl' => '', 'invoice' => '', 'porto_origem_id' => 1, 'porto_destino_id' => 2,
        ], ...$attributes]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }
}
