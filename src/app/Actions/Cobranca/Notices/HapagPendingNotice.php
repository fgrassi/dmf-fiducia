<?php

namespace App\Actions\Cobranca\Notices;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * cron/avisoCobrancaHapag (legado): exportações Hapag (armador 19) com saída confirmada e ctr_desp = 1. A que não tem mais
 * despesa a cobrar (billing p, venda > 0, fora de IC) volta para ctr_desp = 0; as que sobram vão por e-mail ao financeiro.
 */
class HapagPendingNotice
{
    private const HAPAG = 19;

    /** @return int reservas pendentes avisadas */
    public function __invoke(): int
    {
        if (! Notice::HapagPending->enabled()) {
            return 0;
        }

        $pending = fn () => DB::table('embarque as e')
            ->where('e.impor_expor', 'e')
            ->where('e.ctr_desp', 1)
            ->where('e.finalizado', '<>', 'c')
            ->where('e.armador_id', self::HAPAG)
            ->whereExists(fn ($q) => $q->from('departure_confirmation as dc')->whereColumn('dc.ref_embarque', 'e.embarque_id'))
            ->leftJoin('pessoa as p', 'p.pessoa_id', '=', 'e.cliente_id')
            ->orderBy('e.embarque_id')
            ->get(['e.embarque_id', 'e.booking', 'p.nome']);

        foreach ($pending() as $b) {
            $hasExpenses = DB::table('fin_expenses_values')
                ->where('ref_embarque', $b->embarque_id)
                ->where('billing', 'p')
                ->where('selling_rate', '>', 0)
                ->whereNotIn('id', DB::table('fin_charges_items')->whereNotNull('ref_expense')->select('ref_expense'))
                ->exists();

            if (! $hasExpenses) {
                DB::table('embarque')->where('embarque_id', $b->embarque_id)->update(['ctr_desp' => 0]);
            }
        }

        $bookings = $pending();

        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::HapagPending, [
            'lista' => NoticeTable::forNotice(Notice::HapagPending, $bookings->map(fn ($b) => ['reserva' => $b->booking, 'cliente' => $b->nome])),
        ]);

        app(SendNoticeMail::class)($subject, $html, Notice::HapagPending->recipients());

        return $bookings->count();
    }
}
