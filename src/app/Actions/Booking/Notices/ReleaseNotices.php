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
use Illuminate\Support\Facades\DB;

/**
 * Avisos de liberação e confirmação de embarque do módulo cron do legado: avisoLiberacaoEmbarque, avisoEmbarquesNaoConfirmados,
 * avisoEnvioDocsOrigem e avisoConfirmacaoEmbarqueArmadores. Mandam e-mail só quando há reserva a listar; a exceção é a relação dos
 * armadores ao financeiro, que o legado envia todo dia, mesmo vazia.
 */
class ReleaseNotices
{
    private const WINDOW_DAYS = 14;

    private const UNCONFIRMED_SINCE = '2017-01-01';

    /** Armadores do aviso ao financeiro: nome no assunto, ids e dias entre a saída efetiva e o aviso. */
    private const CARRIER_GROUPS = [
        ['name' => 'CMA-CGM/MSC', 'carriers' => [10, 13], 'days' => 10],
        ['name' => 'ZIM', 'carriers' => [14], 'days' => 4],
    ];

    private const FINANCE_SENDER = ['financeiro@dmflog.com.br', 'DMF Logistics do Brasil'];

    /** @return int reservas listadas */
    public function releasePending(): int
    {
        if (! Notice::ReleasePending->enabled()) {
            return 0;
        }

        $bookings = $this->bookings()
            ->where('impor_expor', 'i')
            ->where('finalizado', '<>', 'c')
            ->whereIn('embarque_id', DB::table('liberacao_embarque')->where('status', 0)->select('embarque_id'))
            ->where('chegada_prevista', '>', today()->toDateString())
            ->where('chegada_prevista', '<=', today()->addDays(self::WINDOW_DAYS)->toDateString())
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::ReleasePending, $bookings);
    }

    /** @return int reservas listadas */
    public function unconfirmedDepartures(): int
    {
        if (! Notice::UnconfirmedDepartures->enabled()) {
            return 0;
        }

        $bookings = $this->bookings()
            ->whereDate('saida_prevista', '<=', today()->toDateString())
            ->where('impor_expor', 'i')
            ->where('finalizado', 'n')
            ->where('tipo_embarque', 'm')
            ->whereNotNull('booking')
            ->whereDate('dteCadastro', '>=', self::UNCONFIRMED_SINCE)
            ->whereDoesntHave('departureConfirmations')
            ->orderBy('saida_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::UnconfirmedDepartures, $bookings);
    }

    /** @return int reservas listadas */
    public function originDocsPending(): int
    {
        if (! Notice::OriginDocsPending->enabled()) {
            return 0;
        }

        $bookings = $this->bookings()
            ->whereIn('embarque_id', DB::table('liberacao_embarque_origem')->where('status', 0)->select('embarque_id'))
            ->whereHas('departureConfirmations')
            ->whereBetween('chegada_prevista', [today()->toDateString(), today()->addDays(self::WINDOW_DAYS)->toDateString()])
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::OriginDocsPending, $bookings);
    }

    /** @return int reservas listadas nos dois e-mails (CMA-CGM/MSC e ZIM) */
    public function carrierConfirmations(): int
    {
        if (! Notice::CarrierConfirmations->enabled()) {
            return 0;
        }

        $listed = 0;

        foreach (self::CARRIER_GROUPS as $group) {
            $day = today()->subDays($group['days']);
            $bookings = $this->bookings()
                ->whereIn('armador_id', $group['carriers'])
                ->whereDate('saida_efetiva', $day->toDateString())
                ->whereHas('departureConfirmations')
                ->where('finalizado', '<>', 'c')
                ->where('impor_expor', 'e')
                ->orderBy('armador_id')
                ->orderBy('embarque_id')
                ->get();
            $date = $day->format('d/m/Y');

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::CarrierConfirmations, [
                'data' => $date,
                'armadores' => $group['name'],
                'lista' => $bookings->isEmpty() ? "<p>Nenhuma reserva confirmada no dia {$date}</p>" : NoticeTable::forNotice(Notice::CarrierConfirmations, $bookings),
            ]);
            app(SendNoticeMail::class)($subject, $html, Notice::CarrierConfirmations->recipients(), from: self::FINANCE_SENDER[0], fromName: self::FINANCE_SENDER[1]);
            $listed += $bookings->count();
        }

        return $listed;
    }

    /** @return Builder<Embarque> */
    private function bookings(): Builder
    {
        return Embarque::query()->with(NoticeFields::BOOKING_RELATIONS);
    }

    /**
     * @param  Collection<int, Embarque>  $bookings
     * @return int reservas listadas
     */
    private function list(Notice $notice, Collection $bookings): int
    {
        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => NoticeTable::forNotice($notice, $bookings)]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());

        return $bookings->count();
    }
}
