<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * cron/relatorioEmbarquesBenoit, relatorioSemanalEmbarquesBenoit e embarquesSemChegadaOderich (legado): relatórios de reservas de
 * clientes específicos. Benoit: no dia 1º, os embarques confirmados no mês anterior (ao cliente, ao Impo e ao Financeiro); toda
 * semana, os previstos para sair entre 6 e 13 dias (ao Impo); sem registros os dois saem com "Nenhum registro encontrado.".
 * Oderich: as importações com chegada prevista em até 10 dias e sem chegada efetiva, só se houver alguma.
 * Cassol, Librelato, OpenField (relatorioFretes*), Medlive e os demais ficaram de fora: ver docs/pendente.md.
 *
 * Diferença do legado: na Oderich a reserva sem nenhum tracking sai com a data e o texto vazios (o legado quebrava).
 */
class ClientBookingReports
{
    private const BENOIT = 5674;

    /** CONSERVAS ODERICH S.A. e S/A (GO) */
    private const ODERICH = [3935, 15119];

    /** @return int reservas listadas */
    public function benoitMonthly(): int
    {
        if (! Notice::BenoitMonthlyReport->enabled() || today()->day !== 1) {
            return 0;
        }

        $start = today()->subMonthNoOverflow()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $bookings = $this->benoit()
            ->whereBetween('saida_efetiva', [$start->toDateString(), $end->toDateString()])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('departure_confirmation')->whereColumn('departure_confirmation.ref_embarque', 'embarque.embarque_id'))
            ->orderBy('saida_efetiva')
            ->orderBy('embarque_id')
            ->get();

        $this->send(Notice::BenoitMonthlyReport, $bookings, 'Saida Efetiva', 'saida_efetiva', $start, $end, ['mes' => mb_strtoupper($start->locale('pt_BR')->monthName).'/'.$start->year]);

        return $bookings->count();
    }

    /** @return int reservas listadas */
    public function benoitWeekly(): int
    {
        if (! Notice::BenoitWeeklyReport->enabled()) {
            return 0;
        }

        $start = today()->addDays(6);
        $end = today()->addDays(13);
        $bookings = $this->benoit()
            ->whereBetween('saida_prevista', [$start->toDateString(), $end->toDateString()])
            ->orderBy('saida_prevista')
            ->orderBy('embarque_id')
            ->get();

        $this->send(Notice::BenoitWeeklyReport, $bookings, 'Saida Prevista', 'saida_prevista', $start, $end);

        return $bookings->count();
    }

    /** @return int reservas listadas */
    public function oderichArrivals(): int
    {
        if (! Notice::OderichArrivalsReport->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['cliente', 'armador', 'trackings'])
            ->whereIn('cliente_id', self::ODERICH)
            ->where('impor_expor', 'i')
            ->where('finalizado', '<>', 'c')
            ->whereBetween('chegada_prevista', [today()->toDateString(), today()->addDays(10)->toDateString()])
            ->whereNull('chegada_efetiva')
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        if ($bookings->isEmpty()) {
            return 0;
        }

        $date = fn (?string $value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $rows = $bookings->map(function (Embarque $booking) use ($date) {
            // o último lançado, sem os avisos de CE Mercante
            $last = $booking->trackings->sortByDesc('transborda_id')->first(fn ($tracking) => ! str_starts_with(mb_strtoupper((string) $tracking->descr), 'INFORMAMOS QUE O CE MERCANTE REFERENTE'));

            return [
                $booking->cliente?->nome, $booking->booking, $booking->invoice, $booking->armador?->nome,
                $date($booking->saida_efetiva ?: $booking->saida_prevista).($booking->saida_efetiva ? ' ✓' : ''),
                $date($booking->chegada_prevista), $date($last?->data_reg), $last?->descr,
            ];
        });

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::OderichArrivalsReport, [
            'lista' => new HtmlString(NoticeTable::html(['Cliente', 'Booking', 'Referência', 'Armador', 'ETD', 'ETA', 'Data Último Tracking', 'Último Tracking'], $rows, 'border="1"')),
        ]);
        app(SendNoticeMail::class)($subject, $html, Notice::OderichArrivalsReport->recipients());

        return $bookings->count();
    }

    /** @return Builder<Embarque> */
    private function benoit(): Builder
    {
        return Embarque::query()->with(['portoOrigem', 'portoDestino', 'goods.equipment'])->where('cliente_id', self::BENOIT)->where('finalizado', '<>', 'c');
    }

    /**
     * @param  Collection<int, Embarque>  $bookings
     * @param  array<string, string>  $extra
     */
    private function send(Notice $notice, Collection $bookings, string $dateTitle, string $dateField, Carbon $start, Carbon $end, array $extra = []): void
    {
        $rows = $bookings->map(fn (Embarque $booking) => [
            $booking->booking, $booking->invoice, $booking->portoOrigem?->nome, $booking->portoDestino?->nome,
            $booking->$dateField ? Carbon::parse($booking->$dateField)->format('d/m/Y') : '',
            new HtmlString('<ul>'.$booking->goods->map(fn ($item) => '<li>'.e($item->quantidade.'*'.$item->equipment?->nome).'</li>')->implode('').'</ul>'),
        ]);
        $table = $bookings->isEmpty() ? '<p>Nenhum registro encontrado.</p>' : NoticeTable::html(['Reserva', 'Invoice', 'Origem', 'Destino', $dateTitle, 'Equipamentos'], $rows, 'border="1"');

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, [...$extra, 'inicio' => $start->format('d/m/Y'), 'fim' => $end->format('d/m/Y'), 'lista' => new HtmlString($table)]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());
    }
}
