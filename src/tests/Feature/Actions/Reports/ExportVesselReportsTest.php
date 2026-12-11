<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ExportExpenseChangesReport;
use App\Actions\Reports\ExportVesselReports;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ExportVesselReportsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 08:00:00');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Shanghai'], ['porto_id' => 3, 'nome' => 'Itajaí']]);
        DB::table('navio')->insert([['navio_id' => 1, 'nome' => 'ZETA'], ['navio_id' => 2, 'nome' => 'ALFA']]);
        DB::table('usuario')->insert([['usuario_id' => 1, 'nome' => 'Joana Souza', 'login' => 'joana', 'status' => 1], ['usuario_id' => 2, 'nome' => 'Carlos Lima', 'login' => 'carlos', 'status' => 1]]);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40']);
    }

    public function test_schedule_lists_open_maritime_exports_without_departure_by_vessel(): void
    {
        $this->booking(1, 'ZETA-1', ['navio_id' => 1, 'saida_prevista' => '2026-12-01', 'vg' => 'V1']);
        $this->booking(2, 'ALFA-1', ['navio_id' => 2, 'saida_prevista' => '2026-11-20']);
        $this->booking(3, 'DEPARTED', ['saida_prevista' => '2026-12-01']);
        $this->booking(4, 'OLD', ['saida_prevista' => '2026-07-01']);
        $this->booking(5, 'FUTURE', ['saida_prevista' => '2026-12-10']);
        $this->booking(6, 'CLOSED', ['saida_prevista' => '2026-12-01', 'finalizado' => 'e']);
        $this->booking(7, 'SUSPENDED', ['saida_prevista' => '2026-12-01', 'finalizado' => 'p']);
        $this->booking(8, 'AIR', ['saida_prevista' => '2026-12-01', 'tipo_embarque' => 'a']);
        DB::table('departure_confirmation')->insert(['ref_embarque' => 3, 'created_by' => 1]);
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1]);
        DB::table('bl')->insert(['bl_id' => 1, 'embarque_id' => 1]);
        DB::table('container')->insert(['bl_id' => 1, 'numero' => 'MSKU1234567']);

        $this->assertSame(2, app(ExportVesselReports::class)->schedule());

        $this->assertSame(['Programação de Navios: 03/12/2026'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br', 'tracking@dmflog.com.br', 'draft@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertLessThan(strpos($html, 'ZETA-1'), strpos($html, 'ALFA-1'));
        $this->assertStringContainsString('<li>MSKU1234567</li>', $html);
        $this->assertStringContainsString('<li>2 X 40&#039;HC</li>', $html);
        $this->assertStringContainsString('01/12/2026', $html);
        foreach (['DEPARTED', 'OLD', 'FUTURE', 'CLOSED', 'SUSPENDED', 'AIR'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_schedule_says_so_when_nothing_is_found(): void
    {
        $this->assertSame(0, app(ExportVesselReports::class)->schedule());
        $this->assertStringContainsString('Nenhum registro encontrado.', $this->sentHtml());
    }

    public function test_by_port_sends_one_mail_per_origin_port_with_deadlines_in_the_next_14_days(): void
    {
        $this->booking(1, 'SANTOS-1', ['porto_origem_id' => 1, 'navio_id' => 1, 'vg' => 'V1', 'dead_line_draft_armador' => '2026-12-05 10:00:00']);
        $this->booking(2, 'SANTOS-2', ['porto_origem_id' => 1, 'navio_id' => 1, 'vg' => 'V1', 'dead_line_draft_armador' => '2026-12-04 09:30:00']);
        $this->booking(3, 'ITAJAI-1', ['porto_origem_id' => 3, 'navio_id' => 2, 'vg' => 'V9', 'dead_line_draft_armador' => '2026-12-10 12:00:00']);
        $this->booking(4, 'PAST', ['dead_line_draft_armador' => '2026-12-02 12:00:00']);
        $this->booking(5, 'FAR', ['dead_line_draft_armador' => '2026-12-30 12:00:00']);
        $this->booking(6, 'CANCELED', ['dead_line_draft_armador' => '2026-12-05 12:00:00', 'finalizado' => 'c']);

        $this->assertSame(2, app(ExportVesselReports::class)->byPort());

        $this->assertSame(['Relação de Navios x Porto Itajaí', 'Relação de Navios x Porto Santos'], $this->sentSubjects()->all());
        $this->assertSame(['draft@dmflog.com.br', 'chamado@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('ZETA/V1', $html);
        $this->assertLessThan(strpos($html, 'SANTOS-1'), strpos($html, 'SANTOS-2'));
        $this->assertStringContainsString('04/12/2026 09:30', $html);
        foreach (['PAST', 'FAR', 'CANCELED'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_expense_changes_lists_expenses_created_or_updated_after_the_departure_confirmation(): void
    {
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Dólar', 'symbol' => 'USD'], ['id' => 2, 'name' => 'Real', 'symbol' => 'BRL']]);
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'THC <x>']);
        $this->booking(1, 'CHANGED', ['chegada_prevista' => '2026-12-20']);
        $this->booking(2, 'ARRIVED', ['chegada_prevista' => '2026-12-01']);
        $this->booking(3, 'BEFORE', ['chegada_prevista' => '2026-12-20']);
        foreach ([1, 2, 3] as $id) {
            DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1, 'created_at' => '2026-11-25 10:00:00']);
        }
        $expense = fn (int $booking, string $created, ?string $updated = null) => DB::table('fin_expenses_values')->insert([
            'ref_expense' => 1, 'ref_embarque' => $booking, 'buying_rate' => 1234.5, 'selling_rate' => 2000, 'ref_currency_br' => 1, 'ref_currency_sr' => 2,
            'created_by' => 1, 'updated_by' => $updated ? 2 : null, 'created_at' => $created, 'updated_at' => $updated,
        ]);
        $expense(1, '2026-11-20 08:00:00', '2026-12-01 09:00:00');
        $expense(2, '2026-12-01 09:00:00');
        $expense(3, '2026-11-20 08:00:00');

        $this->assertSame(1, app(ExportExpenseChangesReport::class)());

        $this->assertSame(['Alterações em Exportações'], $this->sentSubjects()->all());
        $this->assertSame(['it@dmflog.com.br', 'douglas@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        foreach (['CHANGED', 'THC &lt;x&gt;', '1.234,50', '2.000,00', 'USD', 'BRL', 'Joana Souza', 'Carlos Lima', '25/11/2026', '01/12/2026'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('ARRIVED', $html);
        $this->assertStringNotContainsString('BEFORE', $html);
    }

    public function test_expense_changes_says_so_when_nothing_is_found(): void
    {
        $this->assertSame(0, app(ExportExpenseChangesReport::class)());
        $this->assertStringContainsString('Nenhum registro encontrado', $this->sentHtml());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'pessoa_id_cliente' => 1, 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'house_bl' => '', 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'navio_id' => 1,
        ], ...$attributes]);
    }
}
