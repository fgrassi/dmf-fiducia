<?php

namespace App\Actions\ContainerTimes\Notices;

use App\Actions\Booking\Tracking\TrackingText;
use App\Actions\Notices\BookingTags;
use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\FinDemurrage;
use App\Models\Transborda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de demurrage e free time do módulo cron do legado, sobre os containers das importações ainda sem data de devolução:
 * avisoDemurrage e avisoDemurrageVendedores (chegada há mais de 20 dias; avisoFreehand e avisoFreehandVendedores, o mesmo para as cargas free hand), avisoFreeTimeProximo (metade do free time usada),
 * relacaoDemurrageCliente, avisoDemurrageCliente (free time vencido) e avisoPreDemurrageCliente (vence em 5, 10 ou 15 dias).
 *
 * Diferenças do legado: os avisos internos só saem quando há o que listar (o legado mandava a tabela vazia); a metade do free time
 * conta a partir da véspera da retirada com data de verdade (o legado fazia `data - 1`, que no dia 1º do mês vira uma data
 * inválida e some da lista); o aviso ao cliente só grava o evento no rastreamento se algum contato recebeu o e-mail.
 */
class DemurrageNotices
{
    private const SYSTEM = 'system@dmflog.com.br';

    private const DEMURRAGE_TEAM = 'info_demurrage@dmflog.com.br';

    /** Container LCL: não tem demurrage. */
    private const LCL = 20;

    /** Frase do rastreamento "Equipamentos sem guia de devolução". */
    private const NOT_RETURNED_PHRASE = 35;

    /** Dias de chegada para o aviso interno e o do vendedor. */
    private const OVERDUE_ARRIVAL_DAYS = 20;

    /** Clientes que não mandam a guia de devolução ou não recebem o aviso (Dufrio, Tramontini). */
    private const EXCLUDED_CLIENTS = [6225, 2894];

    private const SELLER_EXCLUDED_CLIENTS = [6225];

    private const ENDING_EXCLUDED_CLIENTS = [2894];

    /** Dias antes do fim do free time em que o cliente é avisado; o de 5 dias usa o free time da reserva, os outros o do container. */
    private const ENDING_DAYS = [5, 10, 15];

    /** @return int containers listados */
    public function overdue(): int
    {
        return $this->overdueToTeam(Notice::DemurrageOverdue, self::EXCLUDED_CLIENTS);
    }

    /** avisoFreehand: o mesmo aviso para as cargas free hand (loading_type "f"), de qualquer cliente e modal. @return int containers listados */
    public function freehandOverdue(): int
    {
        return $this->overdueToTeam(Notice::FreehandOverdue, [], freehand: true);
    }

    /** @return int vendedores avisados */
    public function overdueBySeller(): int
    {
        return $this->overdueToSellers(Notice::DemurrageSellers, self::SELLER_EXCLUDED_CLIENTS);
    }

    /** avisoFreehandVendedores: sem a regra dos múltiplos de 5, o vendedor recebe todo dia. @return int vendedores avisados */
    public function freehandOverdueBySeller(): int
    {
        return $this->overdueToSellers(Notice::FreehandSellers, [], freehand: true);
    }

    /** @param  list<int>  $excludedClients */
    private function overdueToTeam(Notice $notice, array $excludedClients, bool $freehand = false): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        return $this->list($notice, $this->arrivedLongAgo($excludedClients, $freehand)->get());
    }

    /** @param  list<int>  $excludedClients */
    private function overdueToSellers(Notice $notice, array $excludedClients, bool $freehand = false): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        $sent = 0;
        $bySeller = $this->arrivedLongAgo($excludedClients, $freehand)->get()->groupBy(fn (FinDemurrage $c) => $c->embarque->vendedor_id);
        $sellers = DB::table('vendedor')->whereIn('vendedor_id', $bySeller->keys())->whereNotNull('email')->where('email', '<>', '')->where('ctr_ferias', 0)->orderBy('vendedor_id')->get();

        foreach ($sellers as $seller) {
            // o aviso comum só lembra o vendedor quando os dias desde a chegada são múltiplo de 5
            $containers = $bySeller[$seller->vendedor_id]->filter(fn (FinDemurrage $c) => $freehand || $this->daysSince($c->embarque->chegada_efetiva) % 5 === 0);

            $sent += (int) ($containers->isNotEmpty() && $this->send($notice, $containers, [$seller->email], ['vendedor' => $seller->nome]));
        }

        return $sent;
    }

    /** @return int reservas listadas */
    public function freeTimeHalfUsed(): int
    {
        if (! Notice::FreeTimeHalfUsed->enabled()) {
            return 0;
        }

        $today = today();
        $containers = $this->arrivedImports()
            ->whereNotNull('data_retirada')
            ->whereNotNull('free_time')
            ->whereHas('embarque', fn (Builder $q) => $q->where('finalizado', '<>', 'c'))
            ->get()
            ->filter(function (FinDemurrage $c) use ($today) {
                $start = $c->data_retirada->copy()->subDay();

                return $this->daysBetween($start, $today, signed: true) >= round($c->free_time / 2) && $today->lte($start->copy()->addDays($c->free_time));
            })
            ->unique('ref_embarque')
            ->sortBy('ref_embarque');

        return $this->list(Notice::FreeTimeHalfUsed, $containers);
    }

    /** @return int reservas listadas */
    public function overdueList(): int
    {
        if (! Notice::DemurrageList->enabled()) {
            return 0;
        }

        $groups = $this->overdueGroups($this->arrivedImports()->get());

        $rows = $groups->map(fn (Collection $containers) => '<tr><td width="150px">'.e((string) $containers->first()->embarque->cliente?->nome).'</td><td>'.e((string) $containers->first()->embarque->booking).'</td><td>'.e((string) $containers->first()->embarque->invoice).'</td><td>'.e((string) $containers->first()->embarque->house_bl).'</td><td>'.$this->equipmentTable($containers).'</td></tr>');

        if ($rows->isEmpty()) {
            return 0;
        }

        $list = '<table width="960px" border="1"><tr><th width="150px">Cliente</th><th>Booking</th><th>Invoice</th><th>House BL</th><th>Detalhes do Equipamento</th></tr>'.$rows->implode('').'</table>';
        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::DemurrageList, ['lista' => $list]);
        app(SendNoticeMail::class)($subject, $html, Notice::DemurrageList->recipients());

        return $rows->count();
    }

    /** @return int e-mails enviados aos clientes */
    public function overdueToClients(): int
    {
        if (! Notice::DemurrageClients->enabled()) {
            return 0;
        }

        $containers = $this->arrivedImports(maritimeOnly: true, excludedClients: self::EXCLUDED_CLIENTS)->get();
        $sent = 0;

        foreach ($this->overdueGroups($containers) as $group) {
            $sent += (int) $this->notifyClient(Notice::DemurrageClients, $group, withHistory: true);
        }

        return $sent;
    }

    /** @return int e-mails enviados aos clientes */
    public function freeTimeEndingToClients(): int
    {
        if (! Notice::FreeTimeEnding->enabled()) {
            return 0;
        }

        $sent = 0;
        $containers = $this->arrivedImports(excludedClients: self::ENDING_EXCLUDED_CLIENTS)->whereNotNull('data_retirada')->whereNotNull('free_time')->get();

        foreach (self::ENDING_DAYS as $days) {
            $groups = $containers
                ->filter(fn (FinDemurrage $c) => ($freeTime = $days === 5 ? $c->embarque->free_time : $c->free_time) !== null && $c->data_retirada->copy()->addDays((int) $freeTime - $days)->isSameDay(today()))
                ->groupBy('ref_embarque');

            foreach ($groups as $group) {
                $sent += (int) $this->notifyClient(Notice::FreeTimeEnding, $group, withHistory: false);
            }
        }

        return $sent;
    }

    /** Containers não devolvidos com chegada efetiva há mais de 20 dias, fora LCL: os marítimos que não são free hand ou, com $freehand, só os free hand. */
    private function arrivedLongAgo(array $excludedClients, bool $freehand = false): Builder
    {
        return FinDemurrage::query()
            ->whereNull('data_devolucao')
            ->where('ref_tipo_container', '<>', self::LCL)
            ->whereHas('embarque', fn (Builder $q) => $q
                ->when($freehand, fn (Builder $q) => $q->where('loading_type', 'f'), fn (Builder $q) => $q->where('loading_type', '<>', 'f')->where('tipo_embarque', 'm'))
                ->where('chegada_efetiva', '<=', today()->subDays(self::OVERDUE_ARRIVAL_DAYS)->toDateString())
                ->whereNotIn('cliente_id', $excludedClients)
                ->whereHas('arrivalConfirmations'))
            ->with(array_map(fn (string $relation) => 'embarque.'.$relation, NoticeFields::BOOKING_RELATIONS))
            ->orderBy('id');
    }

    /** Containers não devolvidos de importações com chegada confirmada e alguma carga que não é LCL. */
    private function arrivedImports(bool $maritimeOnly = false, array $excludedClients = []): Builder
    {
        return FinDemurrage::query()
            ->whereNull('data_devolucao')
            ->whereHas('embarque', fn (Builder $q) => $q
                ->where('impor_expor', 'i')
                ->when($maritimeOnly, fn (Builder $q) => $q->where('tipo_embarque', 'm'))
                ->when($excludedClients, fn (Builder $q) => $q->whereNotIn('cliente_id', $excludedClients))
                ->whereHas('arrivalConfirmations')
                ->whereHas('goods', fn (Builder $g) => $g->where('tipo_container_id', '<>', self::LCL)))
            ->with(array_map(fn (string $relation) => 'embarque.'.$relation, NoticeFields::BOOKING_RELATIONS))
            ->orderBy('id');
    }

    /**
     * Containers com o free time vencido, um grupo por reserva e tipo de free time (o do container, ou o da reserva quando o
     * container não tem); a reserva com os dois tipos tem um grupo de cada, como no legado.
     *
     * @param  Collection<int, FinDemurrage>  $containers
     * @return Collection<int, Collection<int, FinDemurrage>>
     */
    private function overdueGroups(Collection $containers): Collection
    {
        return $containers
            ->filter(fn (FinDemurrage $c) => ($end = $this->freeTimeEnd($c)) !== null && today()->gt($end))
            ->groupBy(fn (FinDemurrage $c) => ($c->free_time === null ? 0 : 1).'-'.str_pad((string) $c->ref_embarque, 12, '0', STR_PAD_LEFT))
            ->sortKeys()
            ->values();
    }

    /** O último dia do free time: a retirada mais o free time do container ou, sem ele, o da reserva. */
    private function freeTimeEnd(FinDemurrage $container): ?Carbon
    {
        $days = $container->free_time ?? $container->embarque->free_time;

        return $container->data_retirada === null || $days === null ? null : $container->data_retirada->copy()->addDays((int) $days);
    }

    /**
     * @param  Collection<int, FinDemurrage>  $containers
     * @return int linhas listadas
     */
    private function list(Notice $notice, Collection $containers): int
    {
        if ($containers->isEmpty() || ! $this->send($notice, $containers, $notice->recipients())) {
            return 0;
        }

        return $containers->count();
    }

    /**
     * @param  Collection<int, FinDemurrage>  $containers
     * @param  list<string>  $to
     * @param  array<string, string>  $values
     */
    private function send(Notice $notice, Collection $containers, array $to, array $values = []): bool
    {
        [$subject, $html] = app(RenderNoticeEmail::class)($notice, [...$values, 'lista' => NoticeTable::forNotice($notice, $containers)]);

        return app(SendNoticeMail::class)($subject, $html, $to);
    }

    /**
     * Um e-mail da reserva (um tipo de free time) aos contatos de demurrage, com a cópia oculta do aviso. O aviso de free time
     * vencido também fica no rastreamento da reserva, com a frase 35.
     *
     * @param  Collection<int, FinDemurrage>  $group
     */
    private function notifyClient(Notice $notice, Collection $group, bool $withHistory): bool
    {
        $booking = $group->first()->embarque;
        $to = app(DemurrageRecipients::class)($booking);

        if ($to === []) {
            return false;
        }

        $identification = collect(['Booking' => $booking->booking, 'Invoice' => $booking->invoice, 'House BL' => $booking->house_bl])
            ->filter(fn ($value) => filled($value))
            ->map(fn ($value, $label) => "<b>{$label}:</b> ".e($value))
            ->implode('  ');
        $table = $this->equipmentTable($group);
        $event = null;

        if ($withHistory) {
            $event = $this->recordEvent($booking, $notice, $table, $identification);
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, [
            ...app(BookingTags::class)($booking->getKey()),
            'invoice' => filled($booking->invoice) ? ' / '.$booking->invoice : '',
            'logo' => config('services.tracking.url').'/images/email/logo_head.png',
            'identificacao' => $identification,
            'lista' => $table,
            'historico' => $withHistory ? $this->history($booking) : '',
        ]);

        $sent = app(SendNoticeMail::class)($subject, $html, $to, bcc: $notice->copies(), from: self::SYSTEM, fromName: 'DMF Logistics', replyTo: self::DEMURRAGE_TEAM);

        if (! $sent && $event) {
            $event->delete();
        }

        return $sent;
    }

    private function recordEvent(Embarque $booking, Notice $notice, string $table, string $identification): Transborda
    {
        return Transborda::create([
            'embarque_id' => $booking->getKey(),
            'data_reg' => today()->toDateString(),
            'descr' => '<b>Equipamentos vazios não devolvidos / <i>Empty equipments marked as not returned</i></b><br>'.$identification.'<ul>'.$table.'</ul>',
            'ref_frase_transborda' => self::NOT_RETURNED_PHRASE,
        ]);
    }

    /** TransbordaEmail::getHtmlSecaoHistoricoEventosEmbarque (legado): todas as mensagens da reserva, se o cliente recebe o histórico completo. */
    private function history(Embarque $booking): string
    {
        if (DB::table('pessoa')->where('pessoa_id', $booking->cliente_id)->value('histCompleto') === 'false') {
            return '';
        }

        $events = DB::table('transborda')->where('embarque_id', $booking->getKey())->orderByDesc('transborda_id')->get(['descr', 'data_reg']);

        return $events->isEmpty() ? '' : '<br/><table><tr><th colspan="2"><font face="Verdana" size="2">Eventos/Events</font><br/><hr/></th></tr>'
            .$events->map(fn ($event) => '<tr style="vertical-align:top"><td align="left"><font face="Verdana" size="3"><strong>'.date('d/M/Y', strtotime($event->data_reg)).'</strong></font></td><td><font face="Verdana" size="3">'.TrackingText::html((string) $event->descr).'</font></td></tr><tr><td colspan="2"><hr/></td></tr>')->implode('')
            .'</table>';
    }

    /** @param  Collection<int, FinDemurrage>  $containers */
    private function equipmentTable(Collection $containers): string
    {
        return '<table border="1"><tr><th>Equipment</th><th>Arrival Date</th><th>Free Time</th></tr>'
            .$containers->map(fn (FinDemurrage $c) => '<tr><td>'.e((string) $c->container).'</td><td>'.($c->data_retirada ? $c->data_retirada->format('d/m/Y') : ' ').'</td><td>'.$c->freeTimeDays().'</td></tr>')->implode('')
            .'</table>';
    }

    private function daysSince(string $date): int
    {
        return $this->daysBetween(Carbon::parse($date), today());
    }

    private function daysBetween(Carbon $from, Carbon $to, bool $signed = false): int
    {
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), false);

        return $signed ? $days : abs($days);
    }
}
