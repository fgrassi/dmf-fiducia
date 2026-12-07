<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Avisos de datas da reserva do módulo cron do legado: avisoEta (importações marítimas sem chegada confirmada e ETA em até 3 dias),
 * avisoEtd10Dias (HSUD e Maersk) e avisoEtdHapag (Hapag Lloyd), exportações com ETD próximo, e avisoCargaPronta (importações
 * marítimas com carga pronta daqui a 2 e a 15 dias).
 *
 * Diferenças do legado: só mandam e-mail quando há reserva a listar; o prazo de carga pronta vale para qualquer horário do dia (o
 * legado só pegava o que estava gravado à meia-noite); a Hapag Lloyd aos clientes e agentes (avisoClientesEtdHapag) não foi
 * portada, porque o arquivo do legado tem marcas de conflito de merge e nem executa.
 */
class ScheduleNotices
{
    /** Reservas anteriores à confirmação de chegada não entram. */
    private const ARRIVAL_SINCE = '2020-01-01';

    private const ARRIVAL_DAYS = 3;

    private const HSUD = 5;

    private const MAERSK = 33;

    private const HAPAG = 19;

    /** @return int reservas listadas */
    public function pendingArrival(): int
    {
        if (! Notice::PendingArrival->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->where('impor_expor', 'i')
            ->where('tipo_embarque', 'm')
            ->where('finalizado', '<>', 'c')
            ->whereBetween('chegada_prevista', [self::ARRIVAL_SINCE, today()->addDays(self::ARRIVAL_DAYS)->toDateString()])
            ->whereDoesntHave('arrivalConfirmations')
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->send(Notice::PendingArrival, $bookings);
    }

    /** @return int reservas listadas */
    public function departuresHsudMaersk(): int
    {
        return $this->departures(Notice::DeparturesHsudMaersk, [self::HSUD, self::MAERSK], 10);
    }

    /** @return int reservas listadas */
    public function departuresHapag(): int
    {
        return $this->departures(Notice::DeparturesHapag, [self::HAPAG], 20);
    }

    /** @return int reservas listadas */
    public function cargoReady(): int
    {
        if (! Notice::CargoReady->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with('cliente')
            ->where('tipo_embarque', 'm')
            ->where('impor_expor', 'i')
            ->where('finalizado', '<>', 'c')
            ->where(fn (Builder $q) => $q->whereDate('deadline_carga_armador', today()->addDays(2)->toDateString())->orWhereDate('deadline_carga_armador', today()->addDays(15)->toDateString()))
            ->orderBy('embarque_id')
            ->get();

        $rows = $bookings->map(fn (Embarque $b) => '<li>'.e("{$b->booking} - {$b->cliente?->nome} ({$b->de}) - ".date('d/m/Y', strtotime($b->deadline_carga_armador))).'</li>');

        return $this->send(Notice::CargoReady, $rows, list: fn (Collection $items) => '<ul>'.$items->implode('').'</ul>');
    }

    /**
     * @param  list<int>  $carriers
     * @return int reservas listadas
     */
    private function departures(Notice $notice, array $carriers, int $days): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->whereIn('armador_id', $carriers)
            ->whereBetween('saida_prevista', [today()->toDateString(), today()->addDays($days)->toDateString()])
            ->where('impor_expor', 'e')
            ->where('finalizado', '<>', 'c')
            ->orderBy('saida_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->send($notice, $bookings, replyTo: 'chamado@dmflog.com.br');
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @param  (callable(Collection<int, mixed>): string)|null  $list  monta a lista quando não é tabela
     * @return int linhas listadas
     */
    private function send(Notice $notice, Collection $rows, ?string $replyTo = null, ?callable $list = null): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => $list ? $list($rows) : NoticeTable::forNotice($notice, $rows)]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients(), replyTo: $replyTo);

        return $rows->count();
    }
}
