<?php

namespace App\Actions\Reports;

use Carbon\Carbon;
use TCPDF;

/** insights/index (legado), "Movimento por País" em PDF: a própria tabela, com o período e o total. */
class CountryMovementPdf
{
    private const WIDTHS = [40, 15, 15, 15, 15];

    /** @param  array{rows: list<array<string, mixed>>, shipments: int, containers: int}  $report */
    public function render(array $report, string $from, string $to): TCPDF
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Movimento por País');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(5, 5, 5);
        $pdf->AddPage();

        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->Cell(0, 6, 'MOVIMENTO POR PAÍS', 0, 1, 'C');
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->Cell(0, 5, Carbon::parse($from)->format('d/m/Y').' a '.Carbon::parse($to)->format('d/m/Y'), 0, 1, 'C');
        $pdf->Ln(3);

        $body = implode('', array_map(fn (array $row) => $this->line([
            e($row['country']), $row['shipments'], $this->percent($row['shipmentsPercent']), $row['containers'], $this->percent($row['containersPercent']),
        ]), $report['rows']));

        $pdf->SetFont('Helvetica', '', 8);
        $pdf->writeHTML('<table border="1" cellpadding="2"><thead>'.$this->line(['País', 'Embarques', '% Embarques', 'Containers', '% Containers'], 'font-weight:bold').'</thead>'
            .$body.$this->line(['Total', $report['shipments'], '', $report['containers'], ''], 'font-weight:bold').'</table>');

        return $pdf;
    }

    /** @param  list<int|string>  $cells */
    private function line(array $cells, string $style = ''): string
    {
        return '<tr style="'.$style.'">'.implode('', array_map(
            fn (int|string $cell, int $i) => '<td width="'.self::WIDTHS[$i].'%" align="'.($i ? 'right' : 'left').'">'.$cell.'</td>',
            $cells,
            array_keys($cells),
        )).'</tr>';
    }

    private function percent(float $value): string
    {
        return number_format($value, 2, ',', '.').'%';
    }
}
