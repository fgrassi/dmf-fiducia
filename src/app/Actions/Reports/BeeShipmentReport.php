<?php

namespace App\Actions\Reports;

use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use TCPDF;

/**
 * cron/enviaReservaBee (legado): o "Shipment Report" em PDF das exportações marítimas abertas da BEE LOGISTICS CORPORATION (agente 12440)
 * com ETD nos últimos 180 dias, enviado à equipe dela, com totais de containers e de LCL.
 *
 * Diferenças do legado: reserva com "finalizado" desconhecido sai com o código dele (o legado escrevia "ERRO!"); o corpo do e-mail é
 * editável na tela Avisos por e-mail.
 */
class BeeShipmentReport
{
    private const AGENT = 12440;

    private const DAYS = 180;

    private const STATUSES = ['s' => 'Arrived At Destinantion', 'n' => 'Open', 'c' => 'cancelado'];

    /** @return int reservas listadas */
    public function __invoke(): int
    {
        if (! Notice::BeeShipmentReport->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['exportador', 'importador', 'armador', 'portoOrigem', 'portoDestino', 'navio', 'goods.equipment'])
            ->where('pessoa_id_representante', self::AGENT)
            ->where('finalizado', 'n')
            ->where('tipo_embarque', 'm')
            ->where('saida_prevista', '>=', today()->subDays(self::DAYS)->toDateString())
            ->orderBy('chegada_prevista')
            ->orderBy('data_topo')
            ->orderBy('embarque_id')
            ->get();

        $path = tempnam(sys_get_temp_dir(), 'bee').'.pdf';
        $name = today()->format('dmy').'_'.now()->format('Gi').'_reservas.pdf';
        file_put_contents($path, $this->pdf($bookings)->Output('', 'S'));

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::BeeShipmentReport, []);
        $sent = app(SendNoticeMail::class)($subject, $html, Notice::BeeShipmentReport->recipients(), from: 'exportacao@dmflog.com.br', fromName: 'DMF Logistics', attachments: [$path => $name]);

        @unlink($path);

        return $sent ? $bookings->count() : 0;
    }

    /** @param  Collection<int, Embarque>  $bookings */
    public function pdf(Collection $bookings): TCPDF
    {
        $pdf = new TCPDF('L', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics do Brasil');
        $pdf->SetTitle('DMF Logistics do Brasil - Relatorio de Reservas: BEE LOGISTICS CORPORATION');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(7, 7, 7);
        $pdf->SetAutoPageBreak(true, 7);
        $pdf->AddPage();
        $pdf->Image(resource_path('images/logo.png'), 240, 2, 50, 15);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Write(11, 'Shipment Report:  BEE LOGISTICS CORPORATION - '.today()->format('d/m/Y'));
        $pdf->Ln(11);

        $this->header($pdf);

        $totals = array_fill_keys(['20', '40', 'tank', 'roro', 'outro', 'kg', 'm3'], 0.0);
        $shade = false;

        foreach ($bookings as $booking) {
            $shade = ! $shade;
            $pdf->SetFillColor(...($shade ? [255, 255, 255] : [179, 179, 179]));
            $this->row($pdf, $booking, $this->equipment($booking, $totals));
        }

        $pdf->Ln(5);
        $pdf->SetFillColor(179, 179, 179);
        $this->total($pdf, 'Total Records: ', (string) $bookings->count());
        $this->total($pdf, 'Total Containers 20: ', (string) $totals['20']);
        $this->total($pdf, 'Total Containers 40: ', (string) $totals['40']);
        $this->total($pdf, 'Total Containers Tank: ', (string) $totals['tank']);
        $this->total($pdf, 'Total Containers RoRo: ', (string) $totals['roro']);
        $this->total($pdf, 'Total Containers Other: ', (string) $totals['outro']);
        $this->total($pdf, 'Total Final Containers: ', (string) ($totals['20'] + $totals['40'] + $totals['tank'] + $totals['roro'] + $totals['outro']));
        $pdf->Ln(5);
        $this->total($pdf, 'Total LCL: ', '');
        $this->total($pdf, 'Total Kg', number_format($totals['kg'], 2, ',', '.'));
        $this->total($pdf, 'Total M3', number_format($totals['m3'], 2, ',', '.'));

        return $pdf;
    }

    private function header(TCPDF $pdf): void
    {
        $pdf->SetDrawColor(195, 195, 195);
        $pdf->SetFillColor(45, 45, 45);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 5);

        foreach ([[25, 'Booking'], [45, 'Shipper'], [35, 'Invoice'], [40, 'Consignee'], [25, 'Destination'], [15, 'SS Line'], [20, 'Ship'], [15, 'Loading'], [11, 'ETD'], [11, 'ETA'], [18, 'Status']] as [$width, $title]) {
            $pdf->Cell($width, 5, $title, 'LTR', 0, 'L', true);
        }

        $pdf->Ln(5);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 5);
    }

    private function row(TCPDF $pdf, Embarque $booking, string $equipment): void
    {
        $date = fn (?string $value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $last = $booking->trackings()->first();

        foreach ([
            [25, $booking->booking], [45, $booking->exportador?->nome], [35, $booking->invoice], [40, $booking->importador?->nome], [25, $booking->portoDestino?->nome],
            [15, $booking->armador?->nome], [20, $booking->navio?->nome], [15, $booking->portoOrigem?->nome], [11, $date($booking->saida_prevista)], [11, $date($booking->chegada_prevista)],
            [18, self::STATUSES[$booking->finalizado] ?? $booking->finalizado],
        ] as [$width, $text]) {
            $pdf->Cell($width, 5, (string) $text, 'LTRB', 0, 'L', true);
        }

        $pdf->Ln(5);
        $pdf->Cell(145, 5, $equipment, 'LTRB', 0, 'L', true);
        $pdf->Cell(115, 5, 'HouseBL: '.$booking->house_bl, 'LTRB', 0, 'L', true);
        $pdf->Ln(5);
        $pdf->MultiCell(260, 5, (string) $last?->descr, 1, 'J', false, 1);
        $pdf->Ln(5);
    }

    /** O texto de equipamentos da reserva e a soma nos totais (LCL: o maior entre peso e cubagem). */
    private function equipment(Embarque $booking, array &$totals): string
    {
        return $booking->goods->map(function ($item) use (&$totals) {
            $type = $item->equipment?->tipo;

            if ($type === 'lcl') {
                $weight = (float) $item->gross_weight;
                $volume = (float) $item->cubature;

                if ($weight > $volume) {
                    $totals['kg'] += max($weight, 0);

                    return 'LCL: '.number_format($weight, 2, ',', '.').' kg ';
                }

                $totals['m3'] += max($volume, 0);

                return 'LCL: '.number_format($volume, 2, ',', '.').' m3 ';
            }

            if (isset($totals[$type]) && in_array($type, ['20', '40', 'tank', 'roro', 'outro'], true)) {
                $totals[$type] += (int) $item->quantidade;

                return $item->quantidade.' * '.$item->equipment->nome;
            }

            return null;
        })->filter(fn (?string $text) => $text !== null)->implode(' + ');
    }

    private function total(TCPDF $pdf, string $label, string $value): void
    {
        $pdf->Cell(30, 5, $label, 'LTRB', 0, 'L', true);
        $value !== '' && $pdf->Cell(10, 5, $value, 'LTRB', 0, 'L', true);
        $pdf->Ln(5);
    }
}
