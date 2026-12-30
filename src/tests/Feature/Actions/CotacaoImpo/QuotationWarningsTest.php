<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\QuotationWarnings;
use Illuminate\Support\Facades\DB;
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
}
