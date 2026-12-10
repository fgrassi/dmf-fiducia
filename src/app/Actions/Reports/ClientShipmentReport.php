<?php

namespace App\Actions\Reports;

use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\EnviaReserva;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/enviaReservaHtml (legado): de hora em hora, manda o relatório de reservas aos clientes cuja agenda (Envio de Relatórios,
 * enviareserva) cai no dia da semana e na hora de agora e que têm "Enviar Relatório em HTML" ligado. O relatório lista as reservas
 * abertas do cliente nos últimos 180 dias, como importador (pela data de cadastro) ou exportador (pela saída prevista), com o
 * último rastreamento, free time, equipamento e HBL, e os totais de containers, aéreo e LCL. Vai a quem tem "receber relatório" no
 * cliente: a todos num e-mail só se o cliente recebe coletivo (envio_ind), senão um e-mail por pessoa.
 *
 * Diferenças do legado: a agenda sem reserva a listar não manda relatório vazio; a lista sai na ordem pretendida (chegada e
 * cadastro; o legado perdia o ORDER BY por um ponto e vírgula no meio da consulta); o equipamento sai "a + b" sem o "+" de sobra.
 */
class ClientShipmentReport
{
    private const WINDOW_DAYS = 180;

    private const CONTAINER_TYPES = ['20', '40', 'tank', 'roro', 'outro'];

    /** @return int relatórios enviados (um por agenda com reservas e destinatário) */
    public function __invoke(?CarbonInterface $at = null): int
    {
        $at ??= now();
        $sent = 0;

        $schedules = EnviaReserva::query()
            ->with('cliente')
            ->where('diadasemana', $at->dayOfWeekIso)
            ->whereHas('cliente', fn ($query) => $query->where('reportHtml', 's'))
            ->orderBy('enviareserva_id')
            ->get()
            ->filter(fn (EnviaReserva $schedule) => (int) substr((string) $schedule->horario_envio, 11, 2) === $at->hour);

        foreach ($schedules as $schedule) {
            $client = $schedule->cliente;
            $bookings = $this->bookings($schedule, $at);
            $recipients = $this->recipients($client->pessoa_id);

            if ($bookings->isEmpty() || $recipients->isEmpty()) {
                continue;
            }

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ClientShipmentReport, ['cliente' => $client->nome, 'lista' => $this->table($client->nome, $bookings)]);
            $groups = $client->envio_ind === 's' ? [$recipients->all()] : $recipients->map(fn (string $email) => [$email])->all();

            foreach ($groups as $to) {
                app(SendNoticeMail::class)($subject, $html, $to);
            }

            $sent++;
        }

        return $sent;
    }

    /** @return Collection<int, object> */
    private function bookings(EnviaReserva $schedule, CarbonInterface $at): Collection
    {
        $since = $at->copy()->startOfDay()->subDays(self::WINDOW_DAYS)->toDateString();
        $query = DB::table('embarque as e')
            ->leftJoin('pessoa as pe', 'pe.pessoa_id', '=', 'e.pessoa_id_cliente')
            ->leftJoin('pessoa as pi', 'pi.pessoa_id', '=', 'e.pessoa_id_importador')
            ->leftJoin('armador as a', 'a.armador_id', '=', 'e.armador_id')
            ->leftJoin('porto as po', 'po.porto_id', '=', 'e.porto_origem_id')
            ->leftJoin('porto as pd', 'pd.porto_id', '=', 'e.porto_destino_id')
            ->leftJoin('navio as n', 'n.navio_id', '=', 'e.navio_id')
            ->where('e.finalizado', 'n')
            ->whereIn('e.tipo_embarque', ['a', 'm'])
            ->orderBy('e.chegada_prevista')
            ->orderBy('e.data_topo')
            ->orderBy('e.embarque_id');

        $schedule->tipo_cliente === 'importador'
            ? $query->where('e.pessoa_id_importador', $schedule->cliente_id)->whereDate('e.data_topo', '>=', $since)
            : $query->where('e.pessoa_id_cliente', $schedule->cliente_id)->whereDate('e.saida_prevista', '>=', $since);

        return $query
            ->get(['e.embarque_id', 'e.booking', 'e.invoice', 'e.free_time', 'e.house_bl', 'e.saida_prevista', 'e.chegada_prevista', 'e.data_topo', 'pe.nome as exportador', 'pi.nome as importador', 'a.nome as armador', 'po.nome as porto_origem', 'pd.nome as porto_destino', 'n.nome as navio']);
    }

    /** @return Collection<int, string> e-mails de quem recebe o relatório do cliente */
    private function recipients(int $clientId): Collection
    {
        return DB::table('usuario as u')
            ->join('pessoa_usuario as pu', 'pu.usuario_id', '=', 'u.usuario_id')
            ->where('pu.pessoa_id', $clientId)
            ->where('u.receber_relatorio', 's')
            ->where('u.status', 1)
            ->orderBy('u.usuario_id')
            ->pluck('u.email')
            ->map(fn ($email) => trim((string) $email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();
    }

    /** @param  Collection<int, object>  $bookings */
    private function table(string $client, Collection $bookings): HtmlString
    {
        $totals = array_fill_keys(['20', '40', 'tank', 'roro', 'airKg', 'airM3', 'lclKg', 'lclM3'], 0.0);
        $goods = DB::table('mercadoria as m')
            ->join('tipo_container as t', 't.tipo_container_id', '=', 'm.tipo_container_id')
            ->whereIn('m.embarque_id', $bookings->pluck('embarque_id'))
            ->orderBy('m.mercadoria_id')
            ->get(['m.embarque_id', 'm.quantidade', 'm.gross_weight', 'm.cubature', 't.tipo', 't.nome'])
            ->groupBy('embarque_id');
        $lastTracking = DB::table('transborda')->whereIn('embarque_id', $bookings->pluck('embarque_id'))->orderBy('transborda_id')->pluck('descr', 'embarque_id');

        $html = '<table border="0" cellspacing="0" cellpadding="2"><tr><td colspan="12"><h3>DMF Logistics do Brasil - Relatorio de Reservas: '.e($client).'</h3></td></tr><tr>'
            .collect(['Booking', 'Exportador', 'Fatura', 'Importador', 'Destino', 'Armador', 'Navio', 'Porto', 'Saída', 'Chegada', 'Cadastro', 'Status'])->map(fn (string $title) => "<th>{$title}</th>")->implode('').'</tr>';

        foreach ($bookings->values() as $line => $booking) {
            $equipment = [];

            foreach ($goods->get($booking->embarque_id, collect()) as $item) {
                $equipment[] = $this->equipment($item, $totals);
            }

            $background = $line % 2 === 0 ? '#FCFCFC' : '#CCCCCC';
            $html .= "<tr bgcolor='{$background}'>".collect([$booking->booking, $booking->exportador, $booking->invoice, $booking->importador, $booking->porto_destino, $booking->armador, $booking->navio, $booking->porto_origem, $this->date($booking->saida_prevista), $this->date($booking->chegada_prevista), $this->date($booking->data_topo), 'aberto'])->map(fn ($cell) => '<td>'.e((string) $cell).'</td>')->implode('').'</tr>'
                ."<tr bgcolor='{$background}'><td colspan=\"6\">".e((string) ($lastTracking[$booking->embarque_id] ?? '')).'</td><td colspan="2">Free Time:'.e((string) $booking->free_time).'</td><td colspan="2">Equip.:'.e(implode(' + ', array_filter($equipment))).'</td><td colspan="2">HBL:'.e((string) $booking->house_bl).'</td></tr><tr><td colspan="12">&nbsp;</td></tr>';
        }

        $number = fn (float $value): string => number_format($value, 2, ',', '.');
        $row = fn (string $label, string|int $value = ''): string => "<tr><td colspan=\"3\">{$label}</td><td>{$value}</td></tr>";

        return new HtmlString($html
            .$row('Número de Bookings Encontrados:', $bookings->count())
            .$row('Total de Containers 20:', (int) $totals['20'])
            .$row('Total de Containers 40:', (int) $totals['40'])
            .$row('Total de Containers Tank:', (int) $totals['tank'])
            .$row('Total de Containers RoRo:', (int) $totals['roro'])
            .$row('Total Final de Containers:', (int) ($totals['20'] + $totals['40'] + $totals['roro'] + $totals['tank']))
            .$row('Total de Aereos')
            .'<tr><td></td><td colspan="3"> Total Kg:'.$number($totals['airKg']).'</td></tr><tr><td></td><td colspan="3"> Total M3:'.$number($totals['airM3']).'</td></tr>'
            .$row('Total de LCL')
            .'<tr><td></td><td colspan="3"> Total Kg:'.$number($totals['lclKg']).'</td></tr><tr><td></td><td colspan="3"> Total M3:'.$number($totals['lclM3']).'</td></tr></table>');
    }

    /**
     * O texto do equipamento da mercadoria; soma nos totais. LCL e aéreo mostram o maior entre peso e cubagem.
     *
     * @param  array<string, float>  $totals
     */
    private function equipment(object $item, array &$totals): string
    {
        $number = fn (float $value): string => number_format($value, 2, ',', '.');

        if (in_array($item->tipo, ['lcl', 'aereo'], true)) {
            $label = $item->tipo === 'lcl' ? 'LCL' : 'Air';
            $key = $item->tipo === 'lcl' ? 'lcl' : 'air';
            $byWeight = (float) $item->gross_weight > (float) $item->cubature;
            $value = (float) ($byWeight ? $item->gross_weight : $item->cubature);
            $totals[$key.($byWeight ? 'Kg' : 'M3')] += max($value, 0);

            return "{$label}: {$number($value)} ".($byWeight ? 'kg' : 'm3');
        }

        if (! in_array($item->tipo, self::CONTAINER_TYPES, true)) {
            return '';
        }

        isset($totals[$item->tipo]) && $totals[$item->tipo] += (float) $item->quantidade;

        return "{$item->quantidade} * {$item->nome}";
    }

    private function date(?string $date): string
    {
        return filled($date) && ! str_starts_with($date, '0000') ? date('d/m/Y', strtotime($date)) : '';
    }
}
