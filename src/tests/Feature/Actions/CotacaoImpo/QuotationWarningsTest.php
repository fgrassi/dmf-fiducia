<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\QuotationWarnings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationWarningsTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
    }

    #[TestWith([0, '2026-12-31', ['Consulta de CNPJ: Restrição']])]
    #[TestWith([2, '2026-12-31', ['Consulta de CNPJ: Necessita revisão']])]
    #[TestWith([1, '2026-12-31', []])]
    #[TestWith([0, '2026-01-01', []])]
    public function test_warns_about_the_cnpj_only_while_a_restricted_or_review_result_is_valid(int $status, string $validUntil, array $expected): void
    {
        DB::table('consulta_cnpj')->insert(['pessoa_id' => $this->client, 'status' => $status, 'data_consulta' => $validUntil, 'ativo' => 1, 'created_at' => '2026-01-01', 'created_by' => 1]);

        $this->assertSame($expected, app(QuotationWarnings::class)->client($this->client));
    }

    public function test_shows_the_partial_restrictions_and_the_quotation_note_of_the_client_as_plain_text(): void
    {
        DB::table('restricao_pessoa')->insert(['pessoa_id' => $this->client, 'descricao' => 'Só pré-pago', 'status' => 1, 'created_at' => '2026-01-01', 'created_by' => 1]);
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['obs_cotacao' => '<p>Incluir <b>seguro</b></p>', 'obs' => 'nota geral']);

        $this->assertSame(['Restrição parcial: Só pré-pago', 'Incluir seguro'], app(QuotationWarnings::class)->client($this->client));
    }

    public function test_tells_when_the_seller_is_not_the_one_of_the_office_that_serves_the_client(): void
    {
        $warnings = app(QuotationWarnings::class);
        $this->assertSame('Cliente não está vinculado a nenhum vendedor', $warnings->seller($this->client, 1));

        $mine = DB::table('vendedor')->insertGetId(['nome' => 'Bia', 'sede_id' => 4]);
        $other = DB::table('vendedor')->insertGetId(['nome' => 'Caio', 'sede_id' => 9]);
        DB::table('pessoa_sede')->insert(['pessoa_id' => $this->client, 'sede_id' => 4, 'created_by' => 1]);
        DB::table('vendedor_pessoa')->insert([['vendedor_id' => $other, 'pessoa_id' => $this->client], ['vendedor_id' => $mine, 'pessoa_id' => $this->client]]);

        $this->assertSame('Cliente associado a outro vendedor (Bia)', $warnings->seller($this->client, $other));
        $this->assertNull($warnings->seller($this->client, $mine));
        $this->assertNull($warnings->seller($this->client, null));
    }

    public function test_warns_about_a_destination_port_without_a_broker_matrix(): void
    {
        $warnings = app(QuotationWarnings::class);
        $message = 'Não há Despachante/Matriz de Despesa cadastrado para o Porto de Destino';

        $this->assertSame($message, $warnings->destinationPort($this->destination));

        $this->brokerMatrix($this->expense());

        $this->assertNull($warnings->destinationPort($this->destination));
        $this->assertSame($message, $warnings->destinationPort($this->origin));
    }

    public function test_brings_the_carrier_note_and_the_agent_notes_from_the_newest(): void
    {
        DB::table('armador')->where('armador_id', $this->carrier)->update(['obs' => '<p>Sem reefer</p><p>Até 20t</p>']);
        $author = DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x']);
        DB::table('agente_obs')->insert([
            ['pessoa_id' => $this->agent, 'created_by' => $author, 'created_at' => '2026-01-05 10:00:00', 'observacao' => 'antiga'],
            ['pessoa_id' => $this->agent, 'created_by' => $author, 'created_at' => '2026-03-09 10:00:00', 'observacao' => 'nova'],
        ]);

        $this->assertSame("Observação do Armador: Sem reefer\nAté 20t", app(QuotationWarnings::class)->carrier($this->carrier));
        $this->assertSame(['Ana 09/03/2026: nova', 'Ana 05/01/2026: antiga'], app(QuotationWarnings::class)->agent($this->agent));
    }
}
