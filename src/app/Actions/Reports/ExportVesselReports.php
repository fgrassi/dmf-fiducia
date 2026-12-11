<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/relatorioSaidaNavio e relatorioNavios (legado): a programação dos navios das exportações marítimas. A primeira lista as
 * reservas sem saída confirmada e com ETD nos últimos 120 dias (sai mesmo vazia); a segunda manda um e-mail por porto de origem com
 * os navios e os bookings com deadline de draft nos próximos 14 dias.
 *
 * Diferença do legado: o título da coluna da segunda diz "Deadline Draft Armador" (o campo é o do armador; o legado escrevia "Exportador").
 */
class ExportVesselReports
{
    private const WINDOW_DAYS = 120;

    private const AHEAD_DAYS = 14;

    /** @return int reservas listadas */
    public function schedule(): int
    {
        if (! Notice::VesselSchedule->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->select('embarque.*')
            ->join('navio', 'navio.navio_id', '=', 'embarque.navio_id')
            ->with(['cliente', 'portoOrigem', 'portoDestino', 'navio', 'goods.equipment'])
            ->where('embarque.impor_expor', 'e')
            ->where('embarque.tipo_embarque', 'm')
            ->whereNotIn('embarque.finalizado', ['c', 'e', 'p'])
            ->whereBetween('embarque.saida_prevista', [today()->subDays(self::WINDOW_DAYS)->toDateString(), today()->toDateString()])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('departure_confirmation')->whereColumn('departure_confirmation.ref_embarque', 'embarque.embarque_id'))
            ->orderBy('navio.nome')
            ->orderBy('embarque.booking')
            ->get();

        $containers = DB::table('bl')
            ->join('container', 'container.bl_id', '=', 'bl.bl_id')
            ->whereIn('bl.embarque_id', $bookings->modelKeys())
            ->orderBy('container.container_id')
            ->get(['bl.embarque_id', 'container.numero'])
            ->groupBy('embarque_id');

        $rows = $bookings->map(fn (Embarque $booking) => [
            $booking->booking,
            $booking->cliente?->nome,
            new HtmlString('<ul>'.($containers[$booking->getKey()] ?? collect())->map(fn ($row) => '<li>'.e($row->numero).'</li>')->implode('').'</ul>'),
            new HtmlString('<ul>'.$booking->goods->map(fn ($item) => '<li>'.e($item->quantidade.' X '.$item->equipment?->nome).'</li>')->implode('').'</ul>'),
            $booking->portoOrigem?->nome,
            $booking->portoDestino?->nome,
            $booking->navio?->nome,
            $booking->vg,
            $this->date($booking->saida_prevista),
        ]);

        $table = $bookings->isEmpty()
            ? '<p>Nenhum registro encontrado.</p>'
            : NoticeTable::html(['Booking', 'Exportador', 'Containers', 'Tipo de Equipamento', 'Porto de Embarque', 'Porto de Destino', 'Nome do Navio', 'Viagem', 'ETD'], $rows, 'border="1"');

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::VesselSchedule, ['data' => today()->format('d/m/Y'), 'lista' => new HtmlString($table)]);
        app(SendNoticeMail::class)($subject, $html, Notice::VesselSchedule->recipients());

        return $bookings->count();
    }

    /** @return int e-mails enviados (um por porto de origem) */
    public function byPort(): int
    {
        if (! Notice::VesselsByPort->enabled()) {
            return 0;
        }

        $rows = DB::table('embarque')
            ->join('porto', 'porto.porto_id', '=', 'embarque.porto_origem_id')
            ->join('navio', 'navio.navio_id', '=', 'embarque.navio_id')
            ->where('embarque.impor_expor', 'e')
            ->where('embarque.finalizado', '<>', 'c')
            ->whereBetween('embarque.dead_line_draft_armador', [now()->toDateTimeString(), now()->addDays(self::AHEAD_DAYS)->toDateTimeString()])
            ->orderBy('porto.nome')
            ->orderBy('navio.nome')
            ->orderBy('embarque.vg')
            ->orderBy('embarque.dead_line_draft_armador')
            ->get(['porto.nome as port', 'navio.nome as vessel', 'embarque.vg', 'embarque.booking', 'embarque.dead_line_draft_armador as deadline']);

        $sent = 0;

        foreach ($rows->groupBy('port') as $port => $portRows) {
            $html = '<table border="1" cellpadding="10"><tr><th colspan="2">'.e($port).'</th></tr>';

            foreach ($portRows->groupBy(fn ($row) => $row->vessel.'/'.$row->vg) as $vessel => $vesselRows) {
                $html .= '<tr><th colspan="2">NAVIO/VG</th></tr><tr><td colspan="2" align="center">'.e($vessel).'</td></tr><tr><th>BOOKING</th><th>DEAD LINE DRAFT ARMADOR</th></tr>';
                $html .= $vesselRows->map(fn ($row) => '<tr><td>'.e($row->booking)."</td><td align='right'>".Carbon::parse($row->deadline)->format('d/m/Y H:i').'</td></tr>')->implode('');
            }

            [$subject, $body] = app(RenderNoticeEmail::class)(Notice::VesselsByPort, ['porto' => $port, 'lista' => new HtmlString($html.'</table>')]);
            app(SendNoticeMail::class)($subject, $body, Notice::VesselsByPort->recipients()) && $sent++;
        }

        return $sent;
    }

    private function date(?string $value): string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }
}
