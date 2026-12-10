<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Database\Eloquent\Builder;

/**
 * Avisos de reserva parada do módulo cron do legado: avisoAtualizarReservaExpo (exportação sem tracking há 3 dias) e
 * avisoAtualizarReservaImpo (importação marítima sem tracking há 7 dias). Entra a reserva em andamento, com saída confirmada, cujo
 * último tracking está entre 30 dias atrás e o prazo, e que não tem nenhum tracking depois do prazo.
 */
class StaleTrackingNotices
{
    private const LOOKBACK_DAYS = 30;

    private const PAYMENT = ['Payment request%', 'Payment received%'];

    private const CE_MERCANTE_EXPORT = 'INFORMAMOS QUE O CE MERCANTE REFERENTE%';

    private const CE_MERCANTE_IMPORT = 'INFORMAMOS QUE O CE MERCANTE REFERENTE AO EMBARQUE EM%';

    /** @return int reservas listadas */
    public function staleExports(): int
    {
        return $this->stale(Notice::StaleExportBookings, 'e', 3, [...self::PAYMENT], [...self::PAYMENT, self::CE_MERCANTE_EXPORT]);
    }

    /** @return int reservas listadas */
    public function staleImports(): int
    {
        return $this->stale(Notice::StaleImportBookings, 'i', 7, [self::CE_MERCANTE_IMPORT], [self::CE_MERCANTE_IMPORT], maritimeOnly: true);
    }

    /**
     * @param  list<string>  $ignoredInWindow  textos que não contam como o tracking da janela
     * @param  list<string>  $ignoredAsLast  textos que não contam como o último tracking mostrado
     * @return int reservas listadas
     */
    private function stale(Notice $notice, string $type, int $days, array $ignoredInWindow, array $ignoredAsLast, bool $maritimeOnly = false): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        $limit = today()->subDays($days)->toDateString();
        $bookings = Embarque::query()
            ->with([...NoticeFields::BOOKING_RELATIONS, 'ciaAerea'])
            ->where('impor_expor', $type)
            ->where('finalizado', 'n')
            ->when($maritimeOnly, fn (Builder $query) => $query->where('tipo_embarque', 'm'))
            ->whereHas('departureConfirmations')
            ->whereHas('trackings', fn (Builder $query) => $this->excluding($query->whereBetween('data_reg', [today()->subDays(self::LOOKBACK_DAYS)->toDateString(), $limit]), $ignoredInWindow))
            ->whereDoesntHave('trackings', fn (Builder $query) => $query->where('data_reg', '>', $limit))
            ->get()
            ->each(fn (Embarque $booking) => $booking->setAttribute('ultimo_tracking_em', $this->lastTrackingDate($booking, $type, $ignoredAsLast)))
            ->sortBy([['ultimo_tracking_em', 'asc'], ['embarque_id', 'asc']]);

        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => NoticeTable::forNotice($notice, $bookings)]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());

        return $bookings->count();
    }

    /** A exportação pega o tracking de data mais recente; a importação, o último lançado. */
    private function lastTrackingDate(Embarque $booking, string $type, array $ignored): ?string
    {
        $query = $this->excluding($booking->trackings(), $ignored);
        $query = $type === 'e' ? $query->orderByDesc('data_reg')->orderByDesc('transborda_id') : $query->orderByDesc('transborda_id');

        return $query->first()?->data_reg?->toDateString();
    }

    /**
     * @template TQuery of Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  TQuery  $query
     * @param  list<string>  $ignored
     * @return TQuery
     */
    private function excluding($query, array $ignored)
    {
        foreach ($ignored as $text) {
            $query->where('descr', 'not like', $text);
        }

        return $query;
    }
}
