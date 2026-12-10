<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ClientShipmentReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientShipmentReportTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 09:30:00');
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Cliente <A>', 'reportHtml' => 's', 'envio_ind' => 'n'],
            ['pessoa_id' => 2, 'nome' => 'Exportadora', 'reportHtml' => 'n', 'envio_ind' => 'n'],
            ['pessoa_id' => 3, 'nome' => 'Fornecedor', 'reportHtml' => 'n', 'envio_ind' => 'n'],
        ]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'MAERSK']);
        DB::table('navio')->insert(['navio_id' => 1, 'nome' => 'Navio Um']);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai'], ['porto_id' => 2, 'nome' => 'Santos']]);
        DB::table('tipo_container')->insert([
            ['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40'], ['tipo_container_id' => 2, 'nome' => "20'DC", 'tipo' => '20'],
            ['tipo_container_id' => 3, 'nome' => 'LCL', 'tipo' => 'lcl'], ['tipo_container_id' => 4, 'nome' => 'Air', 'tipo' => 'aereo'],
        ]);
        DB::table('usuario')->insert([
            ['usuario_id' => 1, 'nome' => 'Ana', 'email' => 'ana@cliente.com', 'receber_relatorio' => 's', 'status' => 1],
            ['usuario_id' => 2, 'nome' => 'Bia', 'email' => 'bia@cliente.com', 'receber_relatorio' => 's', 'status' => 1],
            ['usuario_id' => 3, 'nome' => 'Caio', 'email' => 'caio@cliente.com', 'receber_relatorio' => 'n', 'status' => 1],
            ['usuario_id' => 4, 'nome' => 'Dani', 'email' => 'invalido', 'receber_relatorio' => 's', 'status' => 1],
        ]);
        DB::table('pessoa_usuario')->insert([['usuario_id' => 1, 'pessoa_id' => 1], ['usuario_id' => 2, 'pessoa_id' => 1], ['usuario_id' => 3, 'pessoa_id' => 1], ['usuario_id' => 4, 'pessoa_id' => 1]]);
    }

    public function test_sends_one_report_per_recipient_with_the_open_bookings_and_totals_of_the_importer(): void
    {
        $this->schedule(1, 'importador');
        $this->booking(1, 'LATE', ['chegada_prevista' => '2026-12-20', 'saida_prevista' => '2026-11-20', 'invoice' => 'INV <1>', 'house_bl' => 'HBL1']);
        $this->booking(2, 'SOON', ['chegada_prevista' => '2026-11-30', 'data_topo' => '2026-10-01', 'free_time' => 7]);
        $this->booking(3, 'OLD', ['data_topo' => '2026-05-01']);
        $this->booking(4, 'CLOSED', ['finalizado' => 's']);
        $this->booking(5, 'RAIL', ['tipo_embarque' => 'r']);
        $this->booking(6, 'OTHER-IMPORTER', ['pessoa_id_importador' => 3]);
        DB::table('mercadoria')->insert([
            ['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1, 'gross_weight' => null, 'cubature' => null],
            ['embarque_id' => 1, 'quantidade' => 3, 'tipo_container_id' => 2, 'gross_weight' => null, 'cubature' => null],
            ['embarque_id' => 2, 'quantidade' => 1, 'tipo_container_id' => 3, 'gross_weight' => 1500.5, 'cubature' => 3.2],
            ['embarque_id' => 2, 'quantidade' => 1, 'tipo_container_id' => 4, 'gross_weight' => 10, 'cubature' => 12.25],
        ]);
        DB::table('transborda')->insert([['embarque_id' => 1, 'descr' => 'Primeiro'], ['embarque_id' => 1, 'descr' => 'Gate <in>']]);

        $this->assertSame(1, app(ClientShipmentReport::class)());

        $this->assertSame(['DMF Logistics: Shipment Report - Cliente <A>', 'DMF Logistics: Shipment Report - Cliente <A>'], $this->sentSubjects()->all());
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => array_map(fn ($a) => $a->getAddress(), $m->getOriginalMessage()->getTo()))->all();
        $this->assertSame([['ana@cliente.com'], ['bia@cliente.com']], $messages);
        $html = $this->sentHtml();
        $this->assertStringContainsString('<strong>Cliente &lt;A&gt;</strong>', $html);
        $this->assertStringContainsString('<td>SOON</td>', $html);
        $this->assertLessThan(strpos($html, '<td>LATE</td>'), strpos($html, '<td>SOON</td>'));
        $this->assertStringContainsString('<td>INV &lt;1&gt;</td>', $html);
        $this->assertStringContainsString('Gate &lt;in&gt;', $html);
        $this->assertStringContainsString('Equip.:2 * 40&#039;HC + 3 * 20&#039;DC', $html);
        $this->assertStringContainsString('Equip.:LCL: 1.500,50 kg + Air: 12,25 m3', $html);
        $this->assertStringContainsString('<td colspan="3">Número de Bookings Encontrados:</td><td>2</td>', $html);
        $this->assertStringContainsString('<td colspan="3">Total de Containers 40:</td><td>2</td>', $html);
        $this->assertStringContainsString('<td colspan="3">Total Final de Containers:</td><td>5</td>', $html);
        $this->assertStringContainsString('Total Kg:1.500,50', $html);
        $this->assertStringContainsString('Total M3:12,25', $html);
        foreach (['OLD', 'CLOSED', 'RAIL', 'OTHER-IMPORTER'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $html);
        }
    }

    public function test_collective_clients_get_a_single_mail_to_all_recipients_and_exporters_are_listed_by_departure(): void
    {
        DB::table('pessoa')->where('pessoa_id', 1)->update(['envio_ind' => 's']);
        $this->schedule(1, 'exportador');
        $this->booking(1, 'EXPORTED', ['pessoa_id_cliente' => 1, 'pessoa_id_importador' => 2, 'saida_prevista' => '2026-11-20']);
        $this->booking(2, 'LONG-AGO', ['pessoa_id_cliente' => 1, 'saida_prevista' => '2026-05-01']);
        $this->booking(3, 'AS-IMPORTER', ['pessoa_id_cliente' => 3, 'pessoa_id_importador' => 1]);

        $this->assertSame(1, app(ClientShipmentReport::class)());

        $this->assertCount(1, $this->sentSubjects());
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame(['ana@cliente.com', 'bia@cliente.com'], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
        $this->assertStringContainsString('<td>EXPORTED</td>', $this->sentHtml());
        $this->assertStringNotContainsString('>LONG-AGO<', $this->sentHtml());
        $this->assertStringNotContainsString('>AS-IMPORTER<', $this->sentHtml());
    }

    public function test_inactive_users_do_not_receive_the_report(): void
    {
        DB::table('usuario')->insert([
            ['usuario_id' => 5, 'nome' => 'Excluído', 'email' => 'excluido@cliente.com', 'receber_relatorio' => 's', 'status' => -1],
            ['usuario_id' => 6, 'nome' => 'Inativo', 'email' => 'inativo@cliente.com', 'receber_relatorio' => 's', 'status' => 0],
        ]);
        DB::table('pessoa_usuario')->insert([['usuario_id' => 5, 'pessoa_id' => 1], ['usuario_id' => 6, 'pessoa_id' => 1]]);
        DB::table('pessoa')->where('pessoa_id', 1)->update(['envio_ind' => 's']);
        $this->schedule(1, 'importador');
        $this->booking(1, 'BKG');

        $this->assertSame(1, app(ClientShipmentReport::class)());

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame(['ana@cliente.com', 'bia@cliente.com'], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
    }

    public function test_only_schedules_of_this_weekday_and_hour_of_clients_with_html_reports_on_are_sent(): void
    {
        $this->booking(1, 'BKG');
        $this->booking(2, 'BKG-2', ['pessoa_id_importador' => 2]);
        $this->schedule(1, 'importador', weekday: 2);
        $this->schedule(1, 'importador', hour: 10);
        $this->schedule(2, 'importador');
        DB::table('enviareserva')->insert($this->scheduleRow(1, 'importador'));
        DB::table('pessoa')->where('pessoa_id', 3)->update(['reportHtml' => 's']);

        $this->assertSame(1, app(ClientShipmentReport::class)());
        $this->assertCount(2, $this->sentSubjects());
        $this->assertStringContainsString('>BKG<', $this->sentHtml());
        $this->assertStringNotContainsString('>BKG-2<', $this->sentHtml());
    }

    public function test_sends_nothing_without_open_bookings_or_recipients(): void
    {
        $this->schedule(1, 'importador');
        $this->assertSame(0, app(ClientShipmentReport::class)());

        DB::table('usuario')->update(['receber_relatorio' => 'n']);
        $this->booking(1, 'BKG');
        $this->assertSame(0, app(ClientShipmentReport::class)());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    private function schedule(int $clientId, string $type, int $weekday = 1, int $hour = 9): void
    {
        DB::table('enviareserva')->insert($this->scheduleRow($clientId, $type, $weekday, $hour));
    }

    /** @return array<string, mixed> */
    private function scheduleRow(int $clientId, string $type, int $weekday = 1, int $hour = 9): array
    {
        return ['cliente_id' => $clientId, 'tipo_cliente' => $type, 'diadasemana' => $weekday, 'horario_envio' => sprintf('2013-12-06 %02d:00:00', $hour), 'horario_gravou' => '2013-12-06 08:00:00'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 2, 'pessoa_id_cliente' => 2, 'pessoa_id_importador' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'armador_id' => 1, 'navio_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'saida_prevista' => '2026-11-01', 'chegada_prevista' => '2026-12-01', 'data_topo' => '2026-11-01',
        ], ...$attributes]);
    }
}
