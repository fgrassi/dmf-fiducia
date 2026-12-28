<?php

namespace Tests\Feature\Actions\CotacaoExpo;

use App\Actions\CotacaoExpo\QuotationPdf;
use App\Models\CotacaoExpo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuotationPdfTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private const LCL = 20;

    /** O desenho não tem o que conferir além de sair inteiro e quebrar a página; o layout é comparado com o legado. */
    #[TestWith([self::LCL, 2])]
    #[TestWith([self::LCL, 60])]
    #[TestWith([null, 2])]
    #[TestWith([null, 60])]
    public function test_renders_the_proposal_and_the_mirror(?int $lcl, int $expenses): void
    {
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert(['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('tipo_container')->insert(['tipo_container_id' => self::LCL, 'nome' => 'LCL', 'tipo_embarque' => 'm']);
        $final = DB::table('destino_final')->insertGetId(['pessoa_id' => $this->client, 'endereco' => 'Rua 1', 'cidade_id' => 1, 'pais_id' => 10]);
        $quotation = DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'armador_id' => QuotationPdf::MSC, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination,
            'transit_time' => 30, 'validade' => '2026-12-31', 'effective_date' => '2026-11-01', 'mostra_armador' => '1', 'destino_final_id' => $final,
            'peso' => $lcl ? 2500 : null, 'observacao' => str_repeat("Observação\n", 3), 'created_at' => '2026-11-01 10:00:00',
        ]);
        $type = $lcl ?? $this->equipment;
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $quotation, 'tipo_container_id' => $type, 'quantidade' => 1]);

        foreach (range(1, $expenses) as $position) {
            DB::table('cotacao_expo_item')->insert([
                'cotacao_expo_id' => $quotation, 'despesa_id' => $this->expense('Despesa '.$position), 'moeda_compra_id' => self::USD,
                'moeda_venda_id' => self::USD, 'tipo_container_id' => $type, 'valor_venda' => 100, 'local' => (string) ($position % 3), 'all_in' => '0',
            ]);
        }

        $pdf = app(QuotationPdf::class)->render(CotacaoExpo::find($quotation));
        $mirror = app(QuotationPdf::class)->mirror(CotacaoExpo::find($quotation));

        $expenses > 10 ? $this->assertGreaterThan(2, $pdf->getNumPages()) : $this->assertSame(2, $pdf->getNumPages());
        $expenses > 10 ? $this->assertGreaterThan(1, $mirror->getNumPages()) : $this->assertSame(1, $mirror->getNumPages());
        $this->assertStringStartsWith('%PDF', $pdf->Output('proposta.pdf', 'S'));
        $this->assertStringStartsWith('%PDF', $mirror->Output('espelho.pdf', 'S'));
    }

    public function test_the_included_fees_are_not_cut_at_the_first_line(): void
    {
        $this->seedQuotationRegisters();
        $quotation = DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'created_at' => '2026-11-01 10:00:00',
            'transit_time' => 30, 'validade' => '2026-12-31', 'armador_id' => QuotationPdf::MSC,
        ]);
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $quotation, 'tipo_container_id' => $this->equipment, 'quantidade' => 1]);

        foreach (range(1, 40) as $position) {
            DB::table('cotacao_expo_item')->insert([
                'cotacao_expo_id' => $quotation, 'despesa_id' => $this->expense('Inclusa'.$position), 'moeda_compra_id' => self::USD, 'tipo_container_id' => $this->equipment, 'all_in' => '1',
            ]);
        }

        $pdf = app(QuotationPdf::class)->render(CotacaoExpo::find($quotation));
        $pdf->setCompression(false);

        $this->assertStringContainsString('Inclusa40', $pdf->Output('proposta.pdf', 'S'));
    }
}
