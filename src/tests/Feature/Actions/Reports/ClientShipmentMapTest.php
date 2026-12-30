<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Notices\SendNoticeMail;
use App\Actions\Reports\ClientShipmentMap;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientShipmentMapTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 08:00:00');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente <A>'], ['pessoa_id' => 2, 'nome' => 'Sem Contato'], ['pessoa_id' => 4677, 'nome' => 'ACEX'], ['pessoa_id' => 3, 'nome' => 'Parado']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai'], ['porto_id' => 2, 'nome' => 'Santos']]);
        DB::table('tipo_container')->insert([['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40'], ['tipo_container_id' => 20, 'nome' => 'LCL', 'tipo' => 'lcl']]);
        DB::table('usuario')->insert([
            ['usuario_id' => 1, 'nome' => 'Contato', 'login' => 'c1', 'status' => 1, 'email' => 'contato@cliente.com', 'receber_documentos' => 's'],
            ['usuario_id' => 2, 'nome' => 'Sem docs', 'login' => 'c2', 'status' => 1, 'email' => 'semdocs@cliente.com', 'receber_documentos' => 'n'],
        ]);
        foreach ([1 => 1, 2 => 2] as $user => $_) {
            DB::table('pessoa_usuario')->insert(['pessoa_usuario_id' => $user, 'pessoa_id' => 1, 'usuario_id' => $user]);
            DB::table('pessoa_usuario_tipo_usuario')->insert(['pessoa_usuario_id' => $user, 'tipo_usuario_id' => 7]);
        }
    }

    public function test_sends_the_pdf_to_the_import_contacts_of_clients_with_shipments_on_the_water(): void
    {
        $this->booking(1, 1, 'WATER', ['chegada_prevista' => '2026-12-20', 'free_time' => 7]);
        $this->booking(2, 1, 'LCL-ONLY', ['chegada_prevista' => '2026-12-20'], tipo: 20);
        $this->booking(3, 2, 'NO-CONTACT', ['chegada_prevista' => '2026-12-20']);
        $this->booking(4, 4677, 'ACEX', ['chegada_prevista' => '2026-12-20']);
        $this->booking(5, 3, 'ARRIVED-RETURNED', ['chegada_prevista' => '2026-11-20']);

        $sent = [];
        $this->mock(SendNoticeMail::class)->shouldReceive('__invoke')->andReturnUsing(function (...$args) use (&$sent) {
            $sent[] = $args;

            return true;
        });

        $this->assertSame(1, app(ClientShipmentMap::class)());

        $this->assertCount(1, $sent);
        $this->assertSame('[MAPA DE RESERVAS]  Cliente <A> 03/12/2026', $sent[0][0]);
        $this->assertSame(['contato@cliente.com'], $sent[0][2]);
        $this->assertStringContainsString('acompanhamento de seus embarques', $sent[0][1]);
        $this->assertSame('importacao@dmflog.com.br', $sent[0][5]);
        $this->assertSame(['mapa_reserva.pdf'], array_values($sent[0][8]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, int $client, string $booking, array $attributes = [], int $tipo = 1): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => $client, 'pessoa_id_cliente' => $client, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'house_bl' => '', 'invoice' => '', 'porto_origem_id' => 1, 'porto_destino_id' => 2,
        ], ...$attributes]);
        DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
        $id <= 1 || $tipo === 20 ? DB::table('mercadoria')->insert(['embarque_id' => $id, 'quantidade' => 1, 'tipo_container_id' => $tipo]) : DB::table('mercadoria')->insertOrIgnore(['embarque_id' => $id, 'quantidade' => 1, 'tipo_container_id' => 1]);
    }
}
