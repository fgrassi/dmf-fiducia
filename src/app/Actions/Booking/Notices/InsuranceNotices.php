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
 * Avisos de seguro do módulo cron do legado: relacaoEmbarquesNovosSemSeguro (importação com booking programado enviado na semana
 * e seguro não contratado), reservasSemApoliceSeguro (exportação com despesa de seguro e deadline de draft hoje, sem apólice) e
 * verificaReservasSeguro (reserva de seguro sem valores, com a reserva marítima saindo em até 7 dias). Mandam e-mail só quando há
 * reserva a listar.
 */
class InsuranceNotices
{
    /** Frases de rastreamento do "booking programado" enviado ao cliente. */
    private const SCHEDULED_BOOKING_PHRASES = [27, 28];

    /** Incoterms em que o seguro não é da DMF (10 e 11). */
    private const NO_INSURANCE_INCOTERMS = [10, 11];

    /** Despesas de seguro (fin_expenses) que pedem a apólice. */
    private const INSURANCE_EXPENSES = [404, 595, 79];

    private const POLICY_FILE_TYPE = 58;

    private const LOOKBACK_DAYS = 7;

    private const SAILING_DAYS = 7;

    /** @return int reservas listadas */
    public function withoutInsurance(): int
    {
        if (! Notice::NoInsurance->enabled()) {
            return 0;
        }

        $bookings = $this->bookings()
            ->where('impor_expor', 'i')
            ->where('finalizado', 'n')
            ->whereNull('chegada_efetiva')
            ->where('insurance', '<>', 's')
            ->whereNotIn('incoterm_id', self::NO_INSURANCE_INCOTERMS)
            ->whereIn('incoterm_id', DB::table('incoterm')->select('incoterm_id'))
            ->whereHas('cliente')
            ->whereHas('trackings', fn (Builder $query) => $query
                ->whereIn('ref_frase_transborda', self::SCHEDULED_BOOKING_PHRASES)
                ->whereBetween('data_reg', [today()->subDays(self::LOOKBACK_DAYS)->toDateString(), today()->toDateString()]))
            ->orderBy(DB::table('pessoa')->select('nome')->whereColumn('pessoa_id', 'embarque.cliente_id'))
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::NoInsurance, $bookings);
    }

    /** @return int reservas listadas */
    public function missingPolicy(): int
    {
        if (! Notice::MissingPolicy->enabled()) {
            return 0;
        }

        $bookings = $this->bookings()
            ->where('impor_expor', 'e')
            ->where('finalizado', '<>', 'c')
            ->whereIn('embarque_id', DB::table('fin_expenses_values')->whereIn('ref_expense', self::INSURANCE_EXPENSES)->select('ref_embarque'))
            ->whereDate('dead_line_draft_armador', today()->toDateString())
            ->whereNotIn('embarque_id', DB::table('emb_embarque_files')->where('ref_file_type', self::POLICY_FILE_TYPE)->select('ref_embarque'))
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::MissingPolicy, $bookings);
    }

    /** @return int reservas de seguro listadas */
    public function insuranceWithoutValues(): int
    {
        if (! Notice::InsuranceWithoutValues->enabled()) {
            return 0;
        }

        $rows = $this->bookings()
            ->with('linkedBooking')
            ->where('tipo_embarque', 's')
            ->where('finalizado', '<>', 'c')
            ->whereNotIn('embarque_id', DB::table('fin_expenses_values')->select('ref_embarque'))
            ->whereHas('linkedBooking', fn (Builder $query) => $query->where('saida_prevista', '<=', today()->addDays(self::SAILING_DAYS)->toDateString()))
            ->orderBy('embarque_id')
            ->get()
            ->map(fn (Embarque $booking) => [
                'reserva' => $booking->booking,
                'cliente' => $booking->cliente?->nome,
                'reserva_maritima' => $booking->linkedBooking->booking,
                'etd_maritima' => $this->date($booking->linkedBooking->saida_prevista),
            ]);

        return $this->list(Notice::InsuranceWithoutValues, $rows);
    }

    /** @return Builder<Embarque> */
    private function bookings(): Builder
    {
        return Embarque::query()->with(NoticeFields::BOOKING_RELATIONS);
    }

    /**
     * @param  Collection<int, Embarque|array<string, mixed>>  $rows
     * @return int linhas listadas
     */
    private function list(Notice $notice, Collection $rows): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => NoticeTable::forNotice($notice, $rows)]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());

        return $rows->count();
    }

    private function date(?string $date): string
    {
        return filled($date) && ! str_starts_with($date, '0000') ? date('d/m/Y', strtotime($date)) : '';
    }
}
