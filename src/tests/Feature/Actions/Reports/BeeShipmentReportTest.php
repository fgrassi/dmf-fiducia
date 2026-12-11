<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Notices\SendNoticeMail;
use App\Actions\Reports\BeeShipmentReport;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BeeShipmentReportTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 08:00:00');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Exportador <A>'], ['pessoa_id' => 2, 'nome' => 'Importador B']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Hai Phong']]);
        DB::table('tipo_container')->insert([['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40'], ['tipo_container_id' => 2, 'nome' => 'LCL', 'tipo' => 'lcl']]);
    }

    public function test_sends_the_pdf_of_open_bee_maritime_exports_to_the_bee_team(): void
    {
        $this->booking(1, 'LISTED', ['saida_prevista' => '2026-12-01']);
        $this->booking(2, 'OLD', ['saida_prevista' => '2026-04-01']);
        $this->booking(3, 'OTHER-AGENT', ['pessoa_id_representante' => 1]);
        $this->booking(4, 'AIR', ['tipo_embarque' => 'a']);
        $this->booking(5, 'CLOSED', ['finalizado' => 's']);
        DB::table('mercadoria')->insert([['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1, 'gross_weight' => null, 'cubature' => null], ['embarque_id' => 1, 'quantidade' => 1, 'tipo_container_id' => 2, 'gross_weight' => 500, 'cubature' => 3.5]]);
        DB::table('transborda')->insert(['embarque_id' => 1, 'descr' => 'Navio saiu', 'data_reg' => '2026-12-02', 'dteEmbarque' => null, 'ref_frase_transborda' => 1]);

        $sent = [];
        $this->mock(SendNoticeMail::class)->shouldReceive('__invoke')->andReturnUsing(function (...$args) use (&$sent) {
            $sent[] = $args;

            return true;
        });

        $this->assertSame(1, app(BeeShipmentReport::class)());

        $this->assertCount(1, $sent);
        $this->assertSame('DMF Logistics: Shipment Report - BEE LOGISTICS CORPORATION', $sent[0][0]);
        $this->assertSame(['Pony.vnsgn@beelogistics.com', 'Bonnie.vnsgn@beelogistics.com', 'Mary.vnsgn@beelogistics.com'], $sent[0][2]);
        $this->assertSame('exportacao@dmflog.com.br', $sent[0][5]);
        $this->assertSame(['071226_800_reservas.pdf'], array_values($sent[0][8]));
    }

    public function test_pdf_has_the_bookings_and_the_totals(): void
    {
        $this->booking(1, 'LISTED', ['saida_prevista' => '2026-12-01']);
        DB::table('mercadoria')->insert([['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1, 'gross_weight' => null, 'cubature' => null], ['embarque_id' => 1, 'quantidade' => 1, 'tipo_container_id' => 2, 'gross_weight' => 500, 'cubature' => 3.5]]);
        $bookings = Embarque::query()->with(['goods.equipment'])->get();

        $pdf = app(BeeShipmentReport::class)->pdf($bookings)->Output('', 'S');

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'invoice' => "I-{$id}", 'pessoa_id_representante' => 12440, 'pessoa_id_cliente' => 1, 'pessoa_id_importador' => 2, 'impor_expor' => 'e',
            'tipo_embarque' => 'm', 'finalizado' => 'n', 'house_bl' => 'HBL', 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'saida_prevista' => '2026-12-01', 'chegada_prevista' => '2027-01-10',
        ], ...$attributes]);
    }
}
