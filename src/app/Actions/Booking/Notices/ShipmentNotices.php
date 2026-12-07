<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de importação do módulo cron do legado: avisoLcl (LCL marítimo com saída confirmada e sem chegada confirmada, reservas
 * cadastradas desde 2019) e freeHandPendencia (free hand com pendência em aberto e ETA em até 14 dias). Como os demais avisos, só
 * mandam e-mail quando há reserva a listar.
 */
class ShipmentNotices
{
    private const LCL = 20;

    private const LCL_SINCE = '2019-01-01';

    private const FREE_HAND_DAYS = 14;

    /** @return int reservas listadas */
    public function lclPending(): int
    {
        if (! Notice::LclPending->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->whereIn('embarque_id', DB::table('mercadoria')->where('tipo_container_id', self::LCL)->select('embarque_id'))
            ->whereHas('departureConfirmations')
            ->where('finalizado', '<>', 'c')
            ->whereNull('chegada_efetiva')
            ->where('tipo_embarque', 'm')
            ->where('dteCadastro', '>=', self::LCL_SINCE)
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::LclPending, $bookings);
    }

    /** @return int reservas listadas */
    public function freeHandPending(): int
    {
        if (! Notice::FreeHandPending->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->where('loading_type', 'f')
            ->whereIn('embarque_id', DB::table('controle_free_hand')->where('status', 0)->select('embarque_id'))
            ->where('chegada_prevista', '<=', today()->addDays(self::FREE_HAND_DAYS)->toDateString())
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::FreeHandPending, $bookings);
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
