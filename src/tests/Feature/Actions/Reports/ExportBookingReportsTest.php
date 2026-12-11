<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ExportBookingReports;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ExportBookingReportsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 08:00:00');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente <A>'], ['pessoa_id' => 2, 'nome' => 'Importador B']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Shanghai']]);
        DB::table('usuario')->insert(['usuario_id' => 1, 'nome' => 'Joana Souza', 'login' => 'joana', 'status' => 1]);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40']);
    }

    public function test_special_instructions_report_lists_open_exports_with_the_first_instruction(): void
    {
        $this->booking(1, 'LISTED');
        $this->booking(2, 'DEPARTED');
        $this->booking(3, 'NO-INSTRUCTION');
        $this->booking(4, 'CANCELED', ['finalizado' => 'c']);
        $this->booking(5, 'IMPORT', ['impor_expor' => 'i']);
        foreach ([1, 2, 4, 5] as $id) {
            DB::table('instrucao_especial_embarque')->insert(['embarque_id' => $id, 'instrucao' => "Primeira <b>\nlinha", 'created_by' => 1, 'created_at' => '2026-12-01']);
        }
        DB::table('instrucao_especial_embarque')->insert(['embarque_id' => 1, 'instrucao' => 'Segunda', 'created_by' => 1, 'created_at' => '2026-12-02']);
        DB::table('departure_confirmation')->insert(['ref_embarque' => 2, 'created_by' => 1]);

        $this->assertSame(1, app(ExportBookingReports::class)->specialInstructions());

        $this->assertSame(['Reservas de Exportação com Instrução Especial'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br', 'trackingexp@dmflog.com.br', 'trackingimp@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('LISTED', $html);
        $this->assertStringContainsString('Primeira &lt;b&gt;<br />', $html);
        $this->assertStringNotContainsString('Segunda', $html);
        foreach (['DEPARTED', 'NO-INSTRUCTION', 'CANCELED', 'IMPORT'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_special_instructions_report_is_sent_even_when_empty(): void
    {
        $this->assertSame(0, app(ExportBookingReports::class)->specialInstructions());
        $this->assertStringContainsString('Nenhuma reserva com instrução especial cadastrada', $this->sentHtml());
    }

    public function test_remarks_report_lists_only_todays_remarks_and_is_skipped_without_them(): void
    {
        $this->booking(1, 'ABC123');
        $this->assertSame(0, app(ExportBookingReports::class)->remarks());
        $this->assertCount(0, $this->sentSubjects());

        DB::table('observacoes_embarque')->insert([
            ['embarque_id' => 1, 'mensagem' => "Ligar <hoje>\nUrgente", 'created_by' => 1, 'created_at' => '2026-12-03 07:30:00'],
            ['embarque_id' => 1, 'mensagem' => 'Ontem', 'created_by' => 1, 'created_at' => '2026-12-02 23:00:00'],
        ]);

        $this->assertSame(1, app(ExportBookingReports::class)->remarks());

        $this->assertSame(['Relatório de Observações de Embarque - 03/12/2026'], $this->sentSubjects()->all());
        $this->assertSame(['marcia@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('ABC123', $html);
        $this->assertStringContainsString('Ligar &lt;hoje&gt;<br />', $html);
        $this->assertStringContainsString('Joana Souza', $html);
        $this->assertStringContainsString('03/12/2026 07:30', $html);
        $this->assertStringNotContainsString('Ontem', $html);
    }

    public function test_pre_advise_report_uses_the_exceptions_list_ordered_by_eta(): void
    {
        $this->booking(1, 'LATE-ETA', ['saida_efetiva' => '2026-11-20', 'chegada_prevista' => '2026-12-30', 'house_bl' => 'HB1']);
        $this->booking(2, 'EARLY-ETA', ['saida_efetiva' => '2026-11-20', 'chegada_prevista' => '2026-12-10']);
        $this->booking(3, 'RECENT', ['saida_efetiva' => '2026-12-01']);
        $this->booking(4, 'SENT', ['saida_efetiva' => '2026-11-20']);
        $this->booking(5, 'DISMISSED', ['saida_efetiva' => '2026-11-20']);
        $this->booking(6, 'DIRECT', ['saida_efetiva' => '2026-11-20', 'house_bl' => 'BL DIRETO']);
        foreach (range(1, 6) as $id) {
            DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
        }
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1]);
        DB::table('emb_pre_advise')->insert(['ref_embarque' => 4, 'obs' => '', 'created_at' => '2026-11-25']);
        DB::table('excecao_pre_alerta')->insert(['embarque_id' => 5, 'justificativa' => 'x', 'created_by' => 1, 'created_at' => '2026-12-01']);

        $this->assertSame(2, app(ExportBookingReports::class)->withoutPreAdvise());

        $this->assertSame(['[AVISO] Embarques de Exportação sem Pré-Aviso'], $this->sentSubjects()->all());
        $this->assertSame(['draft@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertLessThan(strpos($html, 'LATE-ETA'), strpos($html, 'EARLY-ETA'));
        $this->assertStringContainsString('<li>2 X 40&#039;HC</li>', $html);
        $this->assertStringContainsString('20/11/2026', $html);
        $this->assertStringContainsString('30/12/2026', $html);
        foreach (['RECENT', 'SENT', 'DISMISSED', 'DIRECT'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_pre_advise_report_says_so_when_nothing_is_found(): void
    {
        $this->assertSame(0, app(ExportBookingReports::class)->withoutPreAdvise());
        $this->assertStringContainsString('Nenhum registro encontrado.', $this->sentHtml());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'pessoa_id_cliente' => 1, 'pessoa_id_importador' => 2, 'impor_expor' => 'e', 'tipo_embarque' => 'm',
            'finalizado' => 'n', 'house_bl' => '', 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'saida_prevista' => '2026-12-10',
        ], ...$attributes]);
    }
}
