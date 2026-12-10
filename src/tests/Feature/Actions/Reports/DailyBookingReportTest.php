<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\DailyBookingReport;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DailyBookingReportTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        DB::table('network')->insert(['network_id' => 1, 'nome' => 'WCA']);
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Cliente <A>', 'network_id' => null],
            ['pessoa_id' => 2, 'nome' => 'Agente Chen', 'network_id' => 1],
        ]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'MAERSK']);
        DB::table('cia_aerea')->insert(['id' => 1, 'name' => 'LATAM CARGO']);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Shanghai']]);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Maria da Silva']);
        DB::table('usuario')->insert(['usuario_id' => 1, 'nome' => 'Joana Souza', 'login' => 'joana', 'status' => 1]);
        DB::table('tipo_container')->insert([
            ['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40'], ['tipo_container_id' => 2, 'nome' => 'LCL', 'tipo' => 'lcl'],
        ]);
    }

    public function test_export_report_lists_only_new_bookings_of_today_by_type_and_marks_them_reported(): void
    {
        $this->booking(1, 'MAR', 'e', 'm', ['de' => 'Pedro Alves de Lima', 'place_of_delivery' => 'Depósito X']);
        $this->booking(2, 'AIR', 'e', 'a', ['ref_cia_aerea' => 1]);
        $this->booking(3, 'OLD', 'e', 'm', ['dteCadastro' => '2026-11-08']);
        $this->booking(4, 'IMPORT', 'i', 'm');
        $this->booking(5, 'CANCELED', 'e', 'm', ['finalizado' => 'c']);
        DB::table('mercadoria')->insert([
            ['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1, 'gross_weight' => null, 'cubature' => null],
            ['embarque_id' => 1, 'quantidade' => 1, 'tipo_container_id' => 2, 'gross_weight' => 500, 'cubature' => 3.5],
            ['embarque_id' => 2, 'quantidade' => 1, 'tipo_container_id' => 1, 'gross_weight' => 120.5, 'cubature' => 0.4],
        ]);

        $this->assertSame(2, app(DailyBookingReport::class)->export());

        $this->assertSame(['EXPORT REPORT - 09/11/2026 10:00'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br', 'mgt@dmflog.com.br', 'it@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Relatório de Reservas EXPORT 09/11/2026', $html);
        $this->assertStringContainsString('<th>MARITIMO</th>', $html);
        $this->assertStringContainsString('1 bookings -> 2 ctrs', $html);
        $this->assertStringContainsString('<td align="center">Cliente &lt;A&gt;</td><td align="center">MAERSK</td><td align="center">Santos</td><td align="center">Depósito X</td><td align="center">Agente Chen</td><td align="center">WCA</td><td align="center">2*40&#039;HC + 3,50 /m3</td><td align="center">M. Silva</td><td align="center">P. Lima</td>', str_replace(["\n", "'#f6f6f6'"], ['', '#f6f6f6'], $html));
        $this->assertStringContainsString('<th>AEREO</th>', $html);
        $this->assertStringContainsString('120,50 /kg', $html);
        $this->assertStringContainsString('LATAM CARGO', $html);
        $this->assertStringContainsString('Nenhum cancelamento hoje', $html);
        foreach (['>OLD<', '>IMPORT<'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
        $this->assertSame([1, 2], DB::table('cmn_daily_booking_report')->orderBy('ref_booking')->pluck('ref_booking')->map(fn ($id) => (int) $id)->all());

        $this->assertSame(0, app(DailyBookingReport::class)->export());
        $this->assertCount(2, $this->sentSubjects());
        $this->assertStringContainsString('Nenhum embarque marítimo realizado hoje', $this->sentHtml());
    }

    public function test_the_final_report_after_seven_pm_is_only_sent_when_there_is_a_new_booking(): void
    {
        $this->travelTo('2026-11-09 19:30:00');

        $this->assertSame(0, app(DailyBookingReport::class)->export());
        $this->assertSame([], $this->sentSubjects()->all());

        $this->booking(1, 'LATE', 'e', 'm');
        $this->assertSame(1, app(DailyBookingReport::class)->export());
        $this->assertCount(1, $this->sentSubjects());
    }

    public function test_import_report_has_insurance_and_the_bookings_cancelled_today_with_who_and_why(): void
    {
        DB::table('despachante')->insert(['despachante_id' => 1, 'nome' => 'Despachante Dois']);
        $this->booking(1, 'MAR', 'i', 'm', ['porto_origem_id' => 2]);
        $this->booking(2, 'INS', 'i', 's', ['despachante_id' => 1]);
        $this->booking(3, 'CANCELED-TODAY', 'i', 'm', ['finalizado' => 'c', 'dteCadastro' => '2026-11-01']);
        $this->booking(4, 'CANCELED-BEFORE', 'i', 'm', ['finalizado' => 'c', 'dteCadastro' => '2026-11-01']);
        DB::table('mercadoria')->insert([
            ['embarque_id' => 2, 'quantidade' => 1, 'tipo_container_id' => 2, 'gross_weight' => 1, 'cubature' => 1],
            ['embarque_id' => 3, 'quantidade' => 4, 'tipo_container_id' => 1, 'gross_weight' => null, 'cubature' => null],
        ]);
        DB::table('rastreamento')->insert([
            ['assunto' => 'Embarque Cancelado', 'historico' => "Cliente desistiu\nsem multa <ok>", 'ref_embarque' => 3, 'evento' => 'c', 'created_at' => '2026-11-09', 'created_by' => 1],
            ['assunto' => 'Embarque Cancelado', 'historico' => 'Antigo', 'ref_embarque' => 4, 'evento' => 'c', 'created_at' => '2026-11-08', 'created_by' => 1],
        ]);

        $this->assertSame(2, app(DailyBookingReport::class)->import());

        $this->assertSame(['IMPORT REPORT - 09/11/2026 10:00'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br', 'mgt@dmflog.com.br', 'it@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Relatório de Reservas IMPO 09/11/2026', $html);
        $this->assertStringContainsString('<th>SEGURO</th>', $html);
        $this->assertStringContainsString('<td align="center">Despachante Dois</td>', $html);
        $this->assertStringContainsString('1*LCL', $html);
        $this->assertStringContainsString('<th>CANCELADOS (hoje)</th>', $html);
        $this->assertStringContainsString('4*40&#039;HC', $html);
        $this->assertStringContainsString('Joana Souza', $html);
        $this->assertStringContainsString('Cliente desistiu<br />'."\n".'sem multa &lt;ok&gt;', $html);
        $this->assertStringNotContainsString('Antigo', $html);
        $this->assertSame([1, 2], DB::table('cmn_daily_booking_report')->orderBy('ref_booking')->pluck('ref_booking')->map(fn ($id) => (int) $id)->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, string $operation, string $type, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'pessoa_id_cliente' => 1, 'impor_expor' => $operation, 'tipo_embarque' => $type, 'finalizado' => 'n',
            'dteCadastro' => '2026-11-09', 'armador_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 1, 'vendedor_id' => 1, 'pessoa_id_representante' => 2,
        ], ...$attributes]);
    }
}
