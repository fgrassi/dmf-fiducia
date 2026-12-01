<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\QuotationPdf;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationPdfTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert([['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);
    }

    /** O desenho não tem o que conferir além de sair inteiro; o layout é comparado com o legado. */
    #[TestWith([null, 26])]
    #[TestWith([5, 26])]
    #[TestWith([5, null])]
    public function test_renders_the_proposal_and_the_clauses_pages(?int $weight, ?int $ows): void
    {
        $quotation = $this->quotation();
        $quotation->update(['peso' => $weight, 'mostra_somatorio' => 's', 'mostra_somatorio_iof' => 's', 'observacao' => 'Obs', 'ctt_agente' => 'Agente']);
        $type = $weight ? 20 : $this->equipment;
        DB::table('tipo_container')->insertOrIgnore(['tipo_container_id' => 20, 'nome' => 'LCL', 'tipo_embarque' => 'm']);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $type, 'quantidade' => 1]);

        foreach (['Ocean Freight', 'COMBUSTIVEL', null] as $position => $rule) {
            $expense = $this->expense('Despesa '.$position);
            $this->item($quotation->getKey(), $expense, $type, 1);
            $this->item($quotation->getKey(), $expense, $type, 0);

            if ($rule) {
                $id = DB::table('regra_despesa_cobranca')->insertGetId(['nome' => $rule, 'tipo_embarque' => 'm', 'impor_expor' => 'i']);
                DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => $id, 'despesa_id' => $expense]);
            }
        }

        if ($ows) {
            DB::table('fin_expenses')->insert(['id' => $ows, 'name' => 'OWS', 'ref_unity' => 2]);
            $this->item($quotation->getKey(), $ows, $type, 0);
        }

        $pdf = app(QuotationPdf::class)->render($quotation->fresh());

        $this->assertSame(2, $pdf->getNumPages());
        $this->assertStringStartsWith('%PDF', $pdf->Output('proposta.pdf', 'S'));
    }

    private function item(int $quotation, int $expense, int $type, int $origin): void
    {
        DB::table('cotacao_impo_item')->insert([
            'cotacao_impo_id' => $quotation, 'despesa_id' => $expense, 'moeda_compra_id' => self::USD, 'moeda_venda_id' => self::USD,
            'tipo_container_id' => $type, 'valor_venda' => 100, 'origem' => $origin,
        ]);
    }
}
