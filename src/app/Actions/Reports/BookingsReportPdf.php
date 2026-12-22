<?php

namespace App\Actions\Reports;

use App\Models\Embarque;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use TCPDF;

/**
 * relReserva/relatorioReserva2 (legado), "Reservas" em PDF: marítimo, LCL e aéreo em paisagem, com os filtros ativos e os totais de cada seção.
 * Seguro e desembaraço ficam só na planilha, como no legado. Junta os dois PDFs do legado (o 2.º só trocava a largura das colunas).
 */
class BookingsReportPdf
{
    private const LABELS = ['from' => 'Cadastro de', 'to' => 'Cadastro até', 'booking' => 'Booking', 'invoice' => 'Fatura', 'via' => 'Via', 'place_of_delivery' => 'Place of Delivery', 'closing_by' => 'Fechamento',
        'etd_from' => 'ETD de', 'etd_to' => 'ETD até', 'eta_from' => 'ETA de', 'eta_to' => 'ETA até', 'exit_from' => 'Saída de', 'exit_to' => 'Saída até', 'arrival_from' => 'Chegada de', 'arrival_to' => 'Chegada até'];

    /** filtro => [rótulo, tabela, chave] para os que chegam como id */
    private const LOOKUPS = [
        'exporter' => ['Exportador', 'pessoa', 'pessoa_id'], 'importer' => ['Importador', 'pessoa', 'pessoa_id'], 'client' => ['Cliente', 'pessoa', 'pessoa_id'], 'agent' => ['Agente', 'pessoa', 'pessoa_id'],
        'carrier' => ['Armador', 'armador', 'armador_id'], 'ship' => ['Navio', 'navio', 'navio_id'], 'broker' => ['Despachante', 'despachante', 'despachante_id'], 'dmf_broker' => ['Despachante DMF', 'despachante', 'despachante_id'],
        'origin_port' => ['Porto de Origem', 'porto', 'porto_id'], 'destination_port' => ['Porto de Destino', 'porto', 'porto_id'], 'origin_country' => ['País de Origem', 'paises', 'paises_id'],
        'destination_country' => ['País de Destino', 'paises', 'paises_id'], 'company_group' => ['Grupo de Empresa', 'grupo_empresa', 'grupo_empresa_id'], 'sellers' => ['Vendedor', 'vendedor', 'vendedor_id'],
    ];

    /** @param  array<string, mixed>  $filters */
    public function __invoke(array $filters): TCPDF
    {
        $report = app(BookingsReport::class)($filters);
        $pdf = new TCPDF('L', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Relatório de Reservas');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(7, 5, 7);
        $pdf->AddPage();

        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 8, 'DMF Logistics do Brasil - Relatório de Reservas', 0, 1, 'C');

        if ($active = $this->activeFilters($filters)) {
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->writeHTML('<b>Filtros ativos:</b> '.e(implode(' | ', $active)));
        }

        $date = fn (?string $value) => $value ? Carbon::parse($value)->format('d/m/y') : '';
        $kilos = fn (array $row) => number_format((float) $row['weight'], 2, ',', '.').' /kg · '.number_format((float) $row['volume'], 2, ',', '.').' /m3';
        $status = fn (array $row) => Embarque::STATUSES[$row['status']] ?? (string) $row['status'];
        $containers = [["20'", 5, 'c20'], ["40'", 5, 'c40'], ['Tank', 7, 'tank'], ['RoRo', 7, 'roro'], ['Outro', 7, 'outro']];
        $dates = [['ETD', 7, fn ($r) => $date($r['etd'])], ['Saída', 7, fn ($r) => $date($r['exit'])], ['ETA', 7, fn ($r) => $date($r['eta'])], ['Chegada', 7, fn ($r) => $date($r['arrival'])], ['Cadastro', 7, fn ($r) => $date($r['registered'])]];
        $party = [['Booking', 9, 'booking'], ['Fatura', 11, 'invoice'], ['Exportador', 12, 'exporter'], ['Importador', 12, 'importer'], ['Destino', 9, 'destination']];

        $sections = [
            ['Embarques Marítimos', 'maritime', [...$party, ...$containers, ['Armador', 9, 'carrier'], ['Navio', 9, 'ship'], ['Origem', 9, 'origin'], ...$dates, ['Status', 6, $status]], 'maritime'],
            ['Embarques LCL', 'lcl', [...$party, ['LCL', 12, $kilos], ['Armador', 9, 'carrier'], ['Origem', 9, 'origin'], ...$dates, ['Status', 6, $status]], 'lcl'],
            ['Embarques Aéreos', 'air', [...$party, ['Aéreo', 12, $kilos], ['Cia Aérea', 9, 'airline'], ['Origem', 9, 'origin'], ...$dates, ['Status', 6, $status]], 'air'],
        ];

        $first = true;

        foreach ($sections as [$title, $key, $columns]) {
            if ($report[$key]['rows'] === [] && $report[$key]['totals'] === []) {
                continue;
            }

            $first ? $pdf->Ln(3) : $pdf->AddPage();
            $first = false;
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->Cell(0, 6, $title, 0, 1);
            $pdf->SetFont('Helvetica', '', 5.5);
            $pdf->writeHTML($this->table($columns, $report[$key]['rows']));
            $pdf->SetFont('Helvetica', 'B', 7);
            $pdf->writeHTML($this->totals($key, $report[$key]['totals']));
        }

        return $pdf;
    }

    /** @param  list<array{0: string, 1: int, 2: string|\Closure}>  $columns */
    private function table(array $columns, array $rows): string
    {
        $width = array_sum(array_column($columns, 1));
        $head = '<tr style="background-color:#2d2d2d;color:#ffffff;font-weight:bold">'.implode('', array_map(fn (array $c) => '<th width="'.round($c[1] / $width * 100, 2).'%">'.e($c[0]).'</th>', $columns)).'</tr>';
        $body = implode('', array_map(fn (array $row, int $i) => '<tr style="background-color:'.($i % 2 ? '#ffffff' : '#d9d9d9').'">'.implode('', array_map(
            fn (array $c) => '<td width="'.round($c[1] / $width * 100, 2).'%">'.e(is_string($c[2]) ? (string) ($row[$c[2]] ?? '') : $c[2]($row)).'</td>',
            $columns,
        )).'</tr>', $rows, array_keys($rows)));

        return '<table border="1" cellpadding="2" bordercolor="#c3c3c3"><thead>'.$head.'</thead>'.$body.'</table>';
    }

    /** @param  array<string, int|float>  $totals */
    private function totals(string $section, array $totals): string
    {
        $number = fn (float $value) => number_format($value, 2, ',', '.');
        $lines = $section === 'maritime'
            ? ['Número de Bookings Encontrados' => $totals['bookings'], "Total de Containers 20'" => $totals['20'], "Total de Containers 40'" => $totals['40'], 'Total de Containers Tank' => $totals['tank'],
                'Total de Containers Roro' => $totals['roro'], 'Total de Outros Containers' => $totals['outro'], 'Total Final de Containers' => $totals['containers']]
            : ['Número de Bookings Encontrados' => $totals['bookings'], 'Total de Kg' => $number($totals['kg']), 'Total de M3' => $number($totals['m3'])];

        return '<br><table border="1" cellpadding="2" bordercolor="#c3c3c3" width="30%">'.implode('', array_map(
            fn (string $label, int|string $value) => '<tr><td width="75%">'.e($label).'</td><td width="25%" align="right">'.e((string) $value).'</td></tr>',
            array_keys($lines),
            $lines,
        )).'</table>';
    }

    /** @return list<string> */
    private function activeFilters(array $filters): array
    {
        $active = [];

        foreach (self::LABELS as $name => $label) {
            if (filled($filters[$name] ?? null)) {
                $active[] = $label.': '.(preg_match('/^(from|to|\w+_(from|to))$/', $name) ? Carbon::parse($filters[$name])->format('d/m/Y') : $filters[$name]);
            }
        }

        foreach (self::LOOKUPS as $name => [$label, $table, $key]) {
            if ($ids = array_filter((array) ($filters[$name] ?? []))) {
                $active[] = $label.': '.DB::table($table)->whereIn($key, $ids)->orderBy('nome')->pluck('nome')->implode(', ');
            }
        }

        if (filled($filters['status'] ?? null)) {
            $active[] = 'Status: '.(Embarque::STATUSES[$filters['status']] ?? $filters['status']);
        }

        if (filled($filters['equipment'] ?? null)) {
            $active[] = 'Tipo Container: '.implode(', ', $filters['equipment']);
        }

        return $active;
    }
}
