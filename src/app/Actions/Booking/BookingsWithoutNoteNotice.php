<?php

namespace App\Actions\Booking;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;

/**
 * cron/relacaoReservasSemNota (legado): importações marítimas com as despesas revisadas, não canceladas, com ETA de 2026 em diante
 * e sem Debit Note nem Credit Note anexada. Ficam de fora as reservas em que a DMF é o agente (não há nota de agente a anexar).
 * A observação avisa quando a nota já foi lançada em Notas Variadas e só falta o arquivo.
 *
 * Diferença do legado: o e-mail só sai quando há reserva a listar (o legado mandava "Nenhuma reserva revisada sem nota").
 */
class BookingsWithoutNoteNotice
{
    private const DMF_AGENT = 3198;

    private const FIRST_ETA = '2026-01-01';

    /** emb_embarque_files.ref_file_type: 27 = Debit Note, 35 = Credit Note. */
    private const NOTE_FILE_TYPES = [27, 35];

    /** @return int reservas listadas */
    public function __invoke(): int
    {
        if (! Notice::BookingsWithoutNote->enabled()) {
            return 0;
        }

        $bookings = DB::table('embarque as e')
            ->leftJoin('pessoa as c', 'c.pessoa_id', '=', 'e.cliente_id')
            ->leftJoin('pessoa as a', 'a.pessoa_id', '=', 'e.pessoa_id_representante')
            ->where('e.impor_expor', 'i')
            ->where('e.tipo_embarque', 'm')
            ->where('e.revisao_despesas', 's')
            ->where(fn ($q) => $q->where('e.finalizado', '<>', 'c')->orWhereNull('e.finalizado'))
            ->where(fn ($q) => $q->where('e.pessoa_id_representante', '<>', self::DMF_AGENT)->orWhereNull('e.pessoa_id_representante'))
            ->where('e.chegada_prevista', '>=', self::FIRST_ETA)
            ->whereNotExists(fn ($q) => $q->from('emb_embarque_files as f')->whereColumn('f.ref_embarque', 'e.embarque_id')->whereIn('f.ref_file_type', self::NOTE_FILE_TYPES))
            ->orderByRaw('lower(a.nome)')
            ->orderBy('e.chegada_prevista')
            ->orderBy('e.embarque_id')
            ->get(['e.booking', 'e.chegada_prevista', 'c.nome as client', 'a.nome as agent']);

        if ($bookings->isEmpty()) {
            return 0;
        }

        $posted = DB::table('fin_despesas_variadas')->whereIn('booking', $bookings->pluck('booking'))->pluck('booking')->flip();

        $list = NoticeTable::forNotice(Notice::BookingsWithoutNote, $bookings->map(fn ($b) => [
            'reserva' => $b->booking,
            'cliente' => $b->client,
            'agente' => $b->agent,
            'eta' => date('d/m/Y', strtotime($b->chegada_prevista)),
            'observacao' => $posted->has($b->booking) ? 'Nota lançada, falta anexar o arquivo' : '',
        ]));

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::BookingsWithoutNote, ['lista' => $list]);
        app(SendNoticeMail::class)($subject, $html, Notice::BookingsWithoutNote->recipients());

        return $bookings->count();
    }
}
