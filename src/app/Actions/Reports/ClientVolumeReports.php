<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\FinCharges;
use App\Models\FinCurrenciesRatesValues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * cron/reservasAgro, reservasBenoit, reservasCenterlux, reservasFcc, reservasKilling, reservasSoprano e reservasSopranoDesconto
 * (legado): relatórios internos de clientes com acordo de desconto por container, que saem no dia 1º. Os de embarque listam as reservas
 * com saída confirmada no período e o desconto por container; os de pagamento (Benoit e Soprano) listam as cobranças pagas no mês
 * anterior. Centerlux sai no 1º de mar/jun/set/dez (dez a fev) e Soprano Desconto no 1º de jan/abr/jul/out (os 3 meses anteriores).
 * Dufrio, Visione e Synergy (sem embarque desde 2021 ou nunca) ficaram de fora.
 *
 * Diferenças do legado: o relatório sem reservas diz "Nenhuma reserva no período"; o total de containers do Benoit conta cada reserva
 * uma vez (o legado somava de novo a cada cobrança da mesma reserva); sem PTAX no dia o Soprano deixa a célula vazia (o legado quebrava).
 */
class ClientVolumeReports
{
    private const DISCOUNT_NOTE = '<p>Lembrando que o desconto máximo é igual ao valor total da mensalidade</p>';

    /** @return int reservas listadas */
    public function agro(): int
    {
        return $this->shipped(Notice::ClientReportAgro, 'AGRO INTERNATIONAL', [11688], operation: null, maritimeOnly: true, discount: 50);
    }

    /** @return int reservas listadas */
    public function centerlux(): int
    {
        return $this->shipped(Notice::ClientReportCenterlux, 'CENTERLUX', [6473], operation: 'i', maritimeOnly: true, discount: 50, quarterMonths: [3, 6, 9, 12]);
    }

    /** @return int reservas listadas */
    public function fcc(): int
    {
        return $this->shipped(Notice::ClientReportFcc, 'FCC', [4570], operation: 'i', maritimeOnly: false, discount: 50);
    }

    /** @return int reservas listadas */
    public function killing(): int
    {
        return $this->shipped(Notice::ClientReportKilling, 'Killing', [4727, 12519, 12783, 12887, 13034, 16464], operation: 'i', maritimeOnly: true, discount: 50);
    }

    /** @return int reservas listadas */
    public function sopranoDiscount(): int
    {
        return $this->shipped(Notice::ClientReportSopranoDiscount, 'SOPRANO', [2164], operation: 'i', maritimeOnly: true, discount: 40, quarterMonths: [1, 4, 7, 10]);
    }

    /** @return int cobranças listadas */
    public function benoit(): int
    {
        return $this->paid(Notice::ClientReportBenoit, 'BENOIT', 5674, benoit: true);
    }

    /** @return int cobranças listadas */
    public function soprano(): int
    {
        return $this->paid(Notice::ClientReportSoprano, 'Soprano', 2164, benoit: false);
    }

    /**
     * @param  list<int>  $clients
     * @param  list<int>|null  $quarterMonths  meses em que sai (os 3 meses anteriores); nulo: todo mês, o mês anterior
     */
    private function shipped(Notice $notice, string $name, array $clients, ?string $operation, bool $maritimeOnly, int $discount, ?array $quarterMonths = null): int
    {
        if (! $notice->enabled() || ! $this->isDue($quarterMonths)) {
            return 0;
        }

        [$start, $end] = $this->period($quarterMonths);

        $bookings = Embarque::query()
            ->with(['portoOrigem', 'portoDestino', 'goods.equipment'])
            ->whereIn('cliente_id', $clients)
            ->whereBetween('saida_efetiva', [$start->toDateString(), $end->toDateString()])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('departure_confirmation')->whereColumn('departure_confirmation.ref_embarque', 'embarque.embarque_id'))
            ->when($operation, fn ($q) => $q->where('impor_expor', $operation))
            ->when($maritimeOnly, fn ($q) => $q->where('tipo_embarque', 'm'))
            ->orderBy('saida_efetiva')
            ->orderBy('embarque_id')
            ->get();

        $containers = $this->containers($bookings);
        $table = $bookings->isEmpty() ? $this->empty() : NoticeTable::html(
            ['FATURA/RESERVA', 'SAIDA EFETIVA', 'ORIGEM', 'DESTINO', 'EQUIPAMENTOS'],
            $bookings->map(fn (Embarque $booking) => [$booking->booking.'/'.$booking->invoice, $this->date($booking->saida_efetiva), $booking->portoOrigem?->nome, $booking->portoDestino?->nome, $this->equipment($booking)]),
        );
        $summary = "<p>Houve um total de {$containers} containers embarcados, o que gerou um desconto de R$".number_format($containers * $discount, 2, ',', '.').'.</p>'.self::DISCOUNT_NOTE;

        $this->send($notice, $name, 'embarcadas', $this->periodText($quarterMonths, $start, $end), $table, $summary);

        return $bookings->count();
    }

    private function paid(Notice $notice, string $name, int $client, bool $benoit): int
    {
        if (! $notice->enabled() || ! $this->isDue(null)) {
            return 0;
        }

        [$start, $end] = $this->period(null);

        $charges = FinCharges::query()
            ->with(['embarque.portoOrigem', 'embarque.portoDestino', 'embarque.goods.equipment', 'type', 'bl'])
            ->whereHas('embarque', fn ($q) => $q->where('cliente_id', $client)->when($benoit, fn ($q) => $q->where('tipo_embarque', 'm')))
            ->whereBetween('payment_date', [$start->toDateString(), $end->toDateString()])
            ->when($benoit, fn ($q) => $q->where('ref_type', 1))
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        $rows = $charges->map(fn (FinCharges $charge) => $benoit
            ? [$charge->embarque->booking.'/'.$charge->embarque->invoice, $this->date($charge->embarque->saida_efetiva), $this->date($charge->payment_date), $charge->embarque->portoOrigem?->nome, $charge->embarque->portoDestino?->nome, $this->equipment($charge->embarque)]
            : [$charge->type?->name, $charge->embarque->booking.'/'.$charge->embarque->invoice, $charge->bl?->bl ?: 'nameless BL', $this->date($charge->payment_date), $this->equipment($charge->embarque), $this->ptax($charge->payment_date)]);

        $table = $charges->isEmpty() ? $this->empty() : NoticeTable::html(
            $benoit ? ['FATURA/RESERVA', 'SAIDA EFETIVA', 'DATA PAGAMENTO', 'ORIGEM', 'DESTINO', 'EQUIPAMENTOS'] : ['TIPO', 'FATURA/RESERVA', 'BL', 'DATA PAGAMENTO', 'EQUIPAMENTOS', 'PTAX'],
            $rows,
        );
        $summary = $benoit ? '<p>Houve um total de '.$this->containers($charges->pluck('embarque')->unique('embarque_id')).' containers embarcados.</p>' : '';

        $this->send($notice, $name, 'pagas', 'no mês anterior', $table, $summary);

        return $charges->count();
    }

    /** Sai no dia 1º, e no trimestral só nos meses dele. */
    private function isDue(?array $quarterMonths): bool
    {
        return today()->day === 1 && ($quarterMonths === null || in_array(today()->month, $quarterMonths, true));
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(?array $quarterMonths): array
    {
        $end = today()->subMonthNoOverflow()->endOfMonth();

        return [$quarterMonths === null ? $end->copy()->startOfMonth() : today()->startOfMonth()->subMonthsNoOverflow(3), $end];
    }

    private function periodText(?array $quarterMonths, Carbon $start, Carbon $end): string
    {
        return $quarterMonths === null ? 'no mês anterior' : 'de '.$start->format('d/m/Y').' até '.$end->format('d/m/Y');
    }

    /** @param  Collection<int, Embarque>  $bookings */
    private function containers(Collection $bookings): int
    {
        return (int) $bookings->sum(fn (Embarque $booking) => $booking->goods->sum('quantidade'));
    }

    private function equipment(Embarque $booking): HtmlString
    {
        return new HtmlString('<ul>'.$booking->goods->map(fn ($item) => '<li>'.e($item->quantidade.'*'.$item->equipment?->nome).'</li>')->implode('').'</ul>');
    }

    private function ptax(mixed $date): string
    {
        $rate = FinCurrenciesRatesValues::query()->whereDate('rate_date', $date)->where('ref_currency_rate', 1)->value('rate');

        return $rate === null ? '' : number_format((float) $rate, 4, ',', '.');
    }

    private function date(mixed $value): string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    private function empty(): HtmlString
    {
        return new HtmlString('<p>Nenhuma reserva no período.</p>');
    }

    private function send(Notice $notice, string $name, string $situation, string $period, HtmlString|string $table, string $summary): void
    {
        [$subject, $html] = app(RenderNoticeEmail::class)($notice, [
            'cliente' => $name, 'situacao' => $situation, 'periodo' => $period, 'lista' => new HtmlString((string) $table), 'resumo' => new HtmlString($summary),
        ]);

        app(SendNoticeMail::class)($subject, $html, $notice->recipients());
    }
}
