<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\BookingsReport;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingsReportsTest extends TestCase
{
    use LegacySchema;

    public function test_bookings_report_splits_maritime_lcl_and_air_and_totals_each_section(): void
    {
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Exportadora'], ['pessoa_id' => 2, 'nome' => 'Importadora']]);
        DB::table('armador')->insert(['armador_id' => 1, 'nome' => 'MAERSK']);
        DB::table('tipo_container')->insert([['tipo_container_id' => 1, 'nome' => '40HC', 'tipo' => '40'], ['tipo_container_id' => 2, 'nome' => '20DC', 'tipo' => '20'], ['tipo_container_id' => 20, 'nome' => 'LCL', 'tipo' => 'lcl'], ['tipo_container_id' => 21, 'nome' => 'AIR', 'tipo' => 'aereo']]);
        $base = ['pessoa_id_cliente' => 1, 'pessoa_id_importador' => 2, 'armador_id' => 1, 'data_topo' => '2026-11-10', 'finalizado' => 'n', 'impor_expor' => 'e', 'vendedor_id' => 3];
        $fcl = DB::table('embarque')->insertGetId([...$base, 'booking' => 'FCL1', 'tipo_embarque' => 'm', 'saida_prevista' => '2026-11-20']);
        $lcl = DB::table('embarque')->insertGetId([...$base, 'booking' => 'LCL1', 'tipo_embarque' => 'm']);
        $air = DB::table('embarque')->insertGetId([...$base, 'booking' => 'AIR1', 'tipo_embarque' => 'a']);
        DB::table('embarque')->insert([...$base, 'booking' => 'CAN1', 'tipo_embarque' => 'm', 'finalizado' => 'c']);
        DB::table('embarque')->insert([...$base, 'booking' => 'OLD1', 'tipo_embarque' => 'm', 'data_topo' => '2026-01-01']);
        $clearance = DB::table('embarque')->insertGetId([...$base, 'booking' => 'DES1', 'tipo_embarque' => 'd']);
        DB::table('mercadoria')->insert([
            ['embarque_id' => $fcl, 'tipo_container_id' => 1, 'quantidade' => '2', 'gross_weight' => null, 'cubature' => null],
            ['embarque_id' => $fcl, 'tipo_container_id' => 2, 'quantidade' => '1', 'gross_weight' => null, 'cubature' => null],
            ['embarque_id' => $lcl, 'tipo_container_id' => 20, 'quantidade' => null, 'gross_weight' => 800, 'cubature' => 4],
            ['embarque_id' => $air, 'tipo_container_id' => 21, 'quantidade' => null, 'gross_weight' => 120, 'cubature' => 0.7],
        ]);

        $report = app(BookingsReport::class)(['from' => '2026-11-01', 'to' => '2026-11-30']);

        $this->assertSame(['FCL1'], array_column($report['maritime']['rows'], 'booking'));
        $this->assertSame([2, 1, 1, 3], [$report['maritime']['rows'][0]['c40'], $report['maritime']['rows'][0]['c20'], $report['maritime']['totals']['bookings'], $report['maritime']['totals']['containers']]);
        $this->assertSame(['LCL1'], array_column($report['lcl']['rows'], 'booking'));
        $this->assertEqualsWithDelta(800.0, $report['lcl']['totals']['kg'], 0.01);
        $this->assertSame(['AIR1'], array_column($report['air']['rows'], 'booking'));
        $this->assertEqualsWithDelta(0.7, $report['air']['totals']['m3'], 0.01);
        $this->assertSame(['DES1'], array_column($report['clearance']['rows'], 'booking'));
        $this->assertSame($clearance, $report['clearance']['rows'][0]['id']);
        $this->assertSame(['CAN1'], array_column(app(BookingsReport::class)(['from' => '2026-11-01', 'status' => 'c'])['maritime']['rows'], 'booking'));
        $this->assertSame(['FCL1'], array_column(app(BookingsReport::class)(['equipment' => ['40'], 'sellers' => [3]])['maritime']['rows'], 'booking'));
        $this->assertSame([], app(BookingsReport::class)(['sections' => ['air']])['maritime']['rows']);
        // mais de um tipo marcado: basta ter um deles
        $this->assertSame(['FCL1'], array_column(app(BookingsReport::class)(['equipment' => ['40', 'tank'], 'sellers' => [3]])['maritime']['rows'], 'booking'));
        DB::table('embarque')->where('embarque_id', $fcl)->update(['cliente_id' => 2]);
        DB::table('grupo_empresa_membro')->insert(['grupo_empresa_id' => 4, 'pessoa_id' => 2, 'created_at' => '2026-11-01', 'created_by' => 1]);
        $group = app(BookingsReport::class)(['company_group' => 4]);
        $this->assertSame([['FCL1'], []], [array_column($group['maritime']['rows'], 'booking'), $group['air']['rows']]);
    }
}
