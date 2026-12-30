<?php

namespace Tests\Feature\Actions\AccountingCovers;

use App\Actions\AccountingCovers\CoverPdf;
use App\Models\CapaProcesso;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CoverPdfTest extends TestCase
{
    use LegacySchema;

    public function test_renders_a_pdf_that_continues_on_a_second_page_when_there_are_many_items(): void
    {
        $cover = $this->cover(['impor_expor' => 'e'], ['moeda_id' => 2, 'payment_date' => '2026-03-10']);
        DB::table('capa_processo_despesa_item')->insert(array_map(fn ($i) => ['capa_processo_id' => $cover->getKey(), 'fin_expenses_values_id' => $i, 'nome' => "Despesa {$i}", 'valor' => $i], range(1, 40)));

        $pdf = app(CoverPdf::class)->render($cover);

        $this->assertSame(2, $pdf->getNumPages());
        $this->assertStringStartsWith('%PDF', $pdf->Output('', 'S'));
    }

    /**
     * @param  array<string, mixed>  $booking
     * @param  array<string, mixed>  $cover
     */
    private function cover(array $booking, array $cover): CapaProcesso
    {
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'US$']);
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente SA'], ['pessoa_id' => 2, 'nome' => 'Importadora SA'], ['pessoa_id' => 3, 'nome' => 'Outra SA']]);
        DB::table('sedes')->insert(['id' => 1, 'nome' => 'Porto Alegre']);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Ana', 'sede_id' => 1]);
        DB::table('embarque')->insert(['embarque_id' => 1, 'booking' => 'B1', 'tipo_embarque' => 'm', 'cliente_id' => 3, 'pessoa_id_cliente' => 1, 'pessoa_id_importador' => 2, 'vendedor_id' => 1] + $booking);

        return CapaProcesso::create($cover + ['embarque_id' => 1, 'numero' => 7, 'moeda_id' => 1]);
    }
}
