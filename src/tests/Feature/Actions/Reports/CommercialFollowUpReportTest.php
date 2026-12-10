<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Notices\SendNoticeMail;
use App\Actions\Reports\CommercialFollowUpReport;
use App\Models\CmnClientFup;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CommercialFollowUpReportTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 18:00:00');
        DB::table('cidades')->insert(['cidades_id' => 1, 'nome' => 'Porto Alegre']);
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Cliente <A>', 'cidades_id' => 1],
            ['pessoa_id' => 2, 'nome' => 'Cliente B', 'cidades_id' => null],
        ]);
        DB::table('usuario')->insert([
            ['usuario_id' => 1, 'nome' => 'Joana Souza', 'login' => 'joana', 'status' => 1, 'credentials' => 'export,followup'],
            ['usuario_id' => 2, 'nome' => 'Carlos Lima', 'login' => 'carlos', 'status' => 1, 'credentials' => 'import,followup'],
            ['usuario_id' => 3, 'nome' => 'Vera Vendedora', 'login' => 'vera', 'status' => 1, 'credentials' => 'export,import'],
        ]);
        DB::table('cmn_vendedor_usuario')->insert(['ref_usuario' => 3, 'ref_vendedor' => 1]);
    }

    private function followUp(int $user, string $type, string $description, int $status = 0, int $company = 1): int
    {
        return DB::table('cmn_client_fup')->insertGetId([
            'ref_pessoa' => $company, 'ref_prospect' => null, 'descr' => $description, 'ref_user' => $user, 'created_at' => '2026-12-03',
            'data_ocorrencia' => '2026-12-02', 'status' => $status, 'nota_avaliacao' => 0, 'volume_embarques' => 2, 'abertura' => 3, 'tipo' => $type,
        ]);
    }

    public function test_export_report_lists_the_export_team_follow_ups_and_marks_them_as_reported(): void
    {
        $listed = $this->followUp(1, 'e', "Ligou <hoje>\nSem retorno");
        $this->followUp(2, 'i', 'Importação');
        $this->followUp(3, 'e', 'Vendedora');
        $this->followUp(1, 'e', 'Já relatado', status: 1);

        $this->assertSame(1, app(CommercialFollowUpReport::class)->export());

        $this->assertSame(['Follow Up Comercial Exportacao - 03/12/2026'], $this->sentSubjects()->all());
        $this->assertSame(['fabiano@dmflog.com.br', 'fernando@dmflog.com.br', 'exportacao@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Boa noite!', $html);
        $this->assertStringContainsString('Joana', $html);
        $this->assertStringContainsString('Cliente &lt;A&gt;', $html);
        $this->assertStringContainsString('Exportação', $html);
        $this->assertStringContainsString('Ligou &lt;hoje&gt;<br />', $html);
        $this->assertStringContainsString('02/Dec/26', $html);
        $this->assertStringContainsString('Porto Alegre', $html);
        $this->assertStringContainsString('Poucos embarques no ano', $html);
        $this->assertStringContainsString('Boa abertura', $html);
        $this->assertStringNotContainsString('Importação</td>', $html);
        $this->assertStringNotContainsString('Vendedora', $html);
        $this->assertSame(1, CmnClientFup::find($listed)->status);
        $this->assertSame(0, DB::table('cmn_client_fup')->where('descr', 'Vendedora')->value('status'));
    }

    public function test_import_report_takes_everything_that_is_not_export_and_says_so_when_empty(): void
    {
        $this->followUp(2, 'i', 'Visita ao cliente', company: 2);
        $this->followUp(2, 'f', 'Fiducia');

        $this->assertSame(2, app(CommercialFollowUpReport::class)->import());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Comercial Importação', $html);
        $this->assertStringContainsString('N/D', $html);
        $this->assertStringContainsString('Fiducia', $html);

        $this->assertSame(0, app(CommercialFollowUpReport::class)->import());
        $this->assertCount(2, $this->sentSubjects());
        $this->assertStringContainsString('Nenhum registro realizado', $this->sentHtml());
    }

    public function test_a_failed_send_keeps_the_follow_ups_pending(): void
    {
        $id = $this->followUp(1, 'e', 'Pendente');
        $this->mock(SendNoticeMail::class)->shouldReceive('__invoke')->andReturn(false);

        $this->assertSame(0, app(CommercialFollowUpReport::class)->export());
        $this->assertSame(0, CmnClientFup::find($id)->status);
    }
}
