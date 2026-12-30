<?php

namespace Tests\Feature\Actions\Companies;

use App\Actions\Companies\Notices\CompanyNotices;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CompanyNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        DB::table('usuario')->insert(['usuario_id' => 1, 'nome' => 'Maria <M>', 'login' => 'maria', 'email' => 'maria@dmflog.com.br', 'status' => 1, 'ctr_bloqueio' => 0]);
    }

    public function test_cnpj_notice_lists_companies_whose_active_review_expires_before_fifteen_days_from_now(): void
    {
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Zeta <Z>', 'cnpj' => '11'],
            ['pessoa_id' => 2, 'nome' => 'Alfa', 'cnpj' => '22'],
            ['pessoa_id' => 3, 'nome' => 'Longe', 'cnpj' => '33'],
            ['pessoa_id' => 4, 'nome' => 'Inativa', 'cnpj' => '44'],
        ]);
        DB::table('consulta_cnpj')->insert([
            ['pessoa_id' => 1, 'data_consulta' => '2026-11-23', 'status' => 1, 'observacao' => 'Sem <pendência>', 'created_by' => 1, 'created_at' => '2026-09-01 10:00:00', 'ativo' => 1],
            ['pessoa_id' => 2, 'data_consulta' => '2026-10-01', 'status' => 2, 'observacao' => null, 'created_by' => 1, 'created_at' => '2026-08-01 10:00:00', 'ativo' => 1],
            ['pessoa_id' => 3, 'data_consulta' => '2026-11-24', 'status' => 1, 'observacao' => null, 'created_by' => 1, 'created_at' => '2026-09-01 10:00:00', 'ativo' => 1],
            ['pessoa_id' => 4, 'data_consulta' => '2026-10-01', 'status' => 1, 'observacao' => null, 'created_by' => 1, 'created_at' => '2026-08-01 10:00:00', 'ativo' => 0],
        ]);

        $this->assertSame(2, app(CompanyNotices::class)->cnpjReviews());
        $this->assertSame(['[Aviso] Consultas de Clientes'], $this->sentSubjects()->all());
        $this->assertSame(['chamado@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>Alfa</td><td>22</td><td>01/08/2026</td><td>01/10/2026</td><td>Consulta Expirada</td><td></td></tr><tr><td>Zeta &lt;Z&gt;</td><td>11</td><td>01/09/2026</td><td>23/11/2026</td><td>Sem Restrições</td><td>Sem &lt;pendência&gt;</td>', $this->sentHtml());
        $this->assertStringNotContainsString('Longe', $this->sentHtml());
        $this->assertStringNotContainsString('Inativa', $this->sentHtml());
    }

    public function test_restrictions_report_lists_partial_and_total_restrictions_one_total_per_client(): void
    {
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Parcial Cia', 'ctr_blacklist' => 0],
            ['pessoa_id' => 2, 'nome' => 'Total Cia', 'ctr_blacklist' => 1],
            ['pessoa_id' => 3, 'nome' => 'Outra Total', 'ctr_blacklist' => 1],
            ['pessoa_id' => 4, 'nome' => 'Liberada', 'ctr_blacklist' => 0],
        ]);
        DB::table('restricao_pessoa')->insert([
            ['pessoa_id' => 1, 'descricao' => "Linha 1\nLinha <2>", 'created_at' => '2026-10-01 09:00:00', 'created_by' => 1, 'status' => 1],
            ['pessoa_id' => 4, 'descricao' => 'Encerrada', 'created_at' => '2026-10-01 09:00:00', 'created_by' => 1, 'status' => 0],
        ]);
        DB::table('blacklist_pessoa')->insert([
            ['pessoa_id' => 2, 'created_at' => '2026-09-01 09:00:00', 'created_by' => 1, 'status' => 1, 'justificativa' => 'Antiga'],
            ['pessoa_id' => 2, 'created_at' => '2026-10-05 09:00:00', 'created_by' => 1, 'status' => 1, 'justificativa' => 'Calote'],
            ['pessoa_id' => 3, 'created_at' => '2026-10-06 09:00:00', 'created_by' => 1, 'status' => 1, 'justificativa' => 'Fraude'],
            ['pessoa_id' => 4, 'created_at' => '2026-10-06 09:00:00', 'created_by' => 1, 'status' => 1, 'justificativa' => 'Sem flag'],
        ]);

        $this->assertSame(3, app(CompanyNotices::class)->clientRestrictions());
        $this->assertSame(['[RELATÓRIO] Clientes com tratamento especial'], $this->sentSubjects()->all());
        $this->assertSame(['mgt@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('restrições parciais', $html);
        $this->assertStringContainsString('<td>Parcial Cia</td><td>Linha 1<br />'."\n".'Linha &lt;2&gt;</td><td>Maria &lt;M&gt;</td><td>01/10/2026</td>', $html);
        $this->assertStringContainsString('<td>Outra Total</td><td>Fraude</td><td>Maria &lt;M&gt;</td><td>06/10/2026</td></tr><tr><td>Total Cia</td><td>Calote</td>', $html);
        foreach (['Encerrada', 'Antiga', 'Sem flag'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_the_other_notices_send_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(CompanyNotices::class)->cnpjReviews());
        $this->assertSame(0, app(CompanyNotices::class)->blockedUsers());
        $this->assertSame(0, app(CompanyNotices::class)->newAgents());
        $this->assertSame([], $this->sentSubjects()->all());
    }
}
