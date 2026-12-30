<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ExportQuotationHistoryReport;
use App\Actions\Reports\QuotationHistoryChartData;
use App\Actions\Reports\QuotationHistoryReport;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;
use ZipArchive;

class QuotationHistoryReportTest extends TestCase
{
    use LegacySchema;

    private const FILTERS = ['data_ini' => '2026-10-01', 'data_fim' => '2026-10-31', 'tipo' => 'impo', 'modal' => 'maritimo', 'pais_origem_ids' => [1], 'despesa_ids' => [1]];

    public function test_chart_regroups_the_summary_with_a_weighted_average_and_the_group_min_and_max(): void
    {
        $this->quotations();
        $report = app(QuotationHistoryReport::class)(self::FILTERS + ['agrupamento' => ['mes', 'equipamento']]);
        $chart = fn (array $options) => app(QuotationHistoryChartData::class)($report['resumo'], $report['agrupamento'], $options);

        $this->assertSame(['type' => 'linha', 'x_axis' => ['mes', 'moeda'], 'series' => '', 'metrics' => ['media']], QuotationHistoryChartData::defaults($report['agrupamento']));
        $this->assertSame(['10/2026'], $chart(['x_axis' => ['mes']])['categories']);
        $this->assertSame([150.0], $chart(['x_axis' => ['mes']])['series'][0]['values']);
        $this->assertSame(['10/2026 | EUR', '10/2026 | USD'], $chart(['x_axis' => ['mes', 'moeda']])['categories']);
        $this->assertSame([['Quantidade', [3]], ['Mínimo', [50.0]], ['Máximo', [300.0]]], array_map(fn (array $series) => [$series['name'], $series['values']], $chart(['x_axis' => ['mes'], 'metrics' => ['quantidade', 'minimo', 'maximo']])['series']));
        $this->assertSame([['EUR', [50.0]], ['USD', [200.0]]], array_map(fn (array $series) => [$series['name'], $series['values']], $chart(['x_axis' => ['mes'], 'series' => 'moeda'])['series']));
        $this->assertSame('barra', $chart(['type' => 'barra'])['type']);
    }

    public function test_excel_with_chart_adds_the_data_sheet_and_the_drawing(): void
    {
        $this->quotations();
        $report = app(QuotationHistoryReport::class)(self::FILTERS + ['agrupamento' => ['mes']]);
        $chart = app(QuotationHistoryChartData::class)($report['resumo'], $report['agrupamento'], ['x_axis' => ['mes', 'moeda']]);

        $book = app(ExportQuotationHistoryReport::class)->build($report, false, $chart);
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->setIncludeCharts(true)->save($file);
        $zip = new ZipArchive;
        $zip->open($file);

        $this->assertSame(['Categoria', 'Média'], $book->getSheetByName('Grafico')->rangeToArray('A1:B1')[0]);
        $this->assertSame('10/2026 | EUR', $book->getSheetByName('Grafico')->getCell('A2')->getValue());
        $this->assertNotFalse($zip->locateName('xl/charts/chart1.xml'));
        unlink($file);
    }

    /** Quatro itens da despesa 1 em cotações Impo de outubro: 100 e 300 USD, 50 EUR e um zero (só na lista). */
    private function quotations(): void
    {
        DB::table('paises')->insert(['paises_id' => 1, 'nome' => 'Brasil']);
        DB::table('porto')->insert(['porto_id' => 1, 'nome' => 'Santos', 'uncode' => 'BRSSZ', 'ref_pais' => 1]);
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente A', 'cnpj' => '123']);
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'THC']);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40' HC", 'tipo' => '40', 'tipo_embarque' => 'm']);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Dólar', 'symbol' => 'USD'], ['id' => 2, 'name' => 'Euro', 'symbol' => 'EUR']]);
        DB::table('cotacao_impo')->insert(['cotacao_impo_id' => 1, 'pessoa_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 1, 'transit_time' => 1, 'free_time' => 1, 'armador_id' => 1, 'incoterm_id' => 1, 'validade_max' => '2026-12-31', 'referencia' => 'REF-1', 'created_at' => '2026-10-05 10:00:00']);

        foreach ([[100, 1], [300, 1], [50, 2], [0, 1]] as [$value, $currency]) {
            DB::table('cotacao_impo_item')->insert(['cotacao_impo_id' => 1, 'despesa_id' => 1, 'moeda_compra_id' => 1, 'moeda_venda_id' => $currency, 'valor_venda' => $value, 'tipo_container_id' => 1]);
        }
    }
}
