<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\PerformanceReport;
use App\Models\CotacaoExpo;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PerformanceReportTest extends TestCase
{
    use LegacySchema;

    private int $ana;

    private int $bia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->closer('Ana');
        $this->bia = $this->closer('Bia');
        $outsider = DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1, 'credentials' => 'export']);

        // Ana: duas cotações no período, uma fechada com uma reserva de 3 equipamentos embarcada e confirmada duas vezes
        $closed = $this->quotation($this->ana, CotacaoExpo::ASSOCIATED, '2026-11-05 09:00:00');
        $this->quotation($this->ana, CotacaoExpo::CREATED, '2026-11-30 23:00:00');
        $booking = $this->booking($closed, '2026-11-20', [2, 1]);
        DB::table('departure_confirmation')->insert([['ref_embarque' => $booking, 'created_by' => 1], ['ref_embarque' => $booking, 'created_by' => 1]]);
        // Bia: uma finalizada no período e uma fechada fora dele, com a reserva embarcada e confirmada no período
        $this->quotation($this->bia, CotacaoExpo::FINISHED, '2026-11-10 10:00:00');
        $old = $this->quotation($this->bia, CotacaoExpo::ASSOCIATED, '2026-10-31 23:59:59');
        DB::table('departure_confirmation')->insert(['ref_embarque' => $this->booking($old, '2026-11-02', [1]), 'created_by' => 1]);
        // reserva embarcada sem confirmação de saída não conta
        $this->booking($this->quotation($this->bia, CotacaoExpo::ASSOCIATED, '2026-09-01 10:00:00'), '2026-11-03', [5]);
        // Caio não é responsável pelo fechamento: fica fora das linhas, mas dentro dos totais
        $this->booking($this->quotation($outsider, CotacaoExpo::ASSOCIATED, '2026-11-15 10:00:00'), null, [4]);
    }

    public function test_each_closer_against_the_total_of_every_author(): void
    {
        $report = app(PerformanceReport::class)('2026-11-01', '2026-11-30');

        $this->assertNull($report['author']);
        $this->assertSame([CotacaoExpo::CREATED => 1, CotacaoExpo::ASSOCIATED => 2, CotacaoExpo::FINISHED => 1], $report['statuses']);
        $this->assertSame(['cotacoes' => 4, 'fechamentos' => 2, 'equipamentos' => 7], $report['quotation_totals']);
        $this->assertSame([
            ['id' => $this->ana, 'nome' => 'Ana', 'cotacoes' => 2, 'fechamentos' => 1, 'fechamentos_pct' => 50, 'equipamentos' => 3, 'equipamentos_pct' => 43],
            ['id' => $this->bia, 'nome' => 'Bia', 'cotacoes' => 1, 'fechamentos' => 0, 'fechamentos_pct' => 0, 'equipamentos' => 0, 'equipamentos_pct' => 0],
        ], $report['quotations']);
        // a reserva confirmada duas vezes conta os 3 equipamentos uma vez só
        $this->assertSame(['embarques' => 2, 'equipamentos' => 4], $report['shipped_totals']);
        $this->assertSame([
            ['id' => $this->ana, 'nome' => 'Ana', 'embarques' => 1, 'embarques_pct' => 50, 'equipamentos' => 3, 'equipamentos_pct' => 75],
            ['id' => $this->bia, 'nome' => 'Bia', 'embarques' => 1, 'embarques_pct' => 50, 'equipamentos' => 1, 'equipamentos_pct' => 25],
        ], $report['shipped']);
    }

    public function test_one_closer_keeps_the_total_of_every_author(): void
    {
        $report = app(PerformanceReport::class)('2026-11-01', '2026-11-30', $this->bia);

        $this->assertSame($this->bia, $report['author']);
        $this->assertSame([CotacaoExpo::CREATED => 0, CotacaoExpo::ASSOCIATED => 0, CotacaoExpo::FINISHED => 1], $report['statuses']);
        $this->assertSame([$this->bia], array_column($report['quotations'], 'id'));
        $this->assertSame(['cotacoes' => 4, 'fechamentos' => 2, 'equipamentos' => 7], $report['quotation_totals']);
        $this->assertSame([25], array_column($report['shipped'], 'equipamentos_pct'));
    }

    public function test_an_author_outside_the_closers_counts_as_everyone(): void
    {
        $outsider = (int) DB::table('usuario')->where('nome', 'Caio')->value('usuario_id');

        $this->assertNull(app(PerformanceReport::class)('2026-11-01', '2026-11-30', $outsider)['author']);
    }

    private function closer(string $name): int
    {
        $id = DB::table('usuario')->insertGetId(['nome' => $name, 'login' => strtolower($name), 'senha' => 'x', 'status' => 1, 'credentials' => 'export,fechamento']);
        DB::table('pessoa_usuario')->insert(['usuario_id' => $id, 'pessoa_id' => 2]);

        return $id;
    }

    private function quotation(int $author, int $status, string $createdAt): int
    {
        return DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'transit_time' => 30, 'armador_id' => 1, 'validade' => '2026-12-31',
            'created_by' => $author, 'created_at' => $createdAt, 'status' => $status,
        ]);
    }

    /** @param  list<int>  $quantities */
    private function booking(int $quotation, ?string $departure, array $quantities): int
    {
        $booking = DB::table('embarque')->insertGetId(['cotacao_expo_id' => $quotation, 'saida_efetiva' => $departure]);

        foreach ($quantities as $quantity) {
            DB::table('mercadoria')->insert(['embarque_id' => $booking, 'quantidade' => $quantity]);
        }

        return $booking;
    }
}
