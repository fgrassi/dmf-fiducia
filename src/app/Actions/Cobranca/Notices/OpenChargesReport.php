<?php

namespace App\Actions\Cobranca\Notices;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Cobranca\ChargeStatus;
use App\Enums\Notice;
use App\Models\FinCharges;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * cron/relatorioCobrancaAberta (legado): relatório interno das ICs marítimas/aéreas em aberto há 7 dias ou mais, com os dias
 * desde a saída (EXPO) ou chegada (IMPO) efetiva e desde a geração. Como no legado, a coluna de data mostra sempre a saída
 * efetiva, mesmo em IMPO (onde a diferença usa a chegada).
 */
class OpenChargesReport
{
    /** @return int ICs no relatório */
    public function __invoke(): int
    {
        if (! Notice::OpenChargesReport->enabled()) {
            return 0;
        }

        $charges = FinCharges::with('embarque', 'bl', 'type')
            ->where('status', ChargeStatus::Open)
            ->whereDate('created_at', '<=', today()->subDays(7))
            ->whereHas('embarque', fn ($q) => $q->whereIn('tipo_embarque', ['m', 'a']))
            ->orderBy('id')
            ->get();

        if ($charges->isEmpty()) {
            return 0;
        }

        $rows = $charges->map(function (FinCharges $c) {
            $e = $c->embarque;
            $vessel = $e->impor_expor === 'e' ? $e->saida_efetiva : $e->chegada_efetiva;
            $vesselDate = filled($vessel) && ! str_starts_with($vessel, '0000') ? Carbon::parse($vessel)->startOfDay() : null;
            $exit = filled($e->saida_efetiva) && ! str_starts_with($e->saida_efetiva, '0000') ? Carbon::parse($e->saida_efetiva)->format('d/m/Y') : '';

            return [
                'tipo' => $c->type?->name,
                'cliente' => DB::table('pessoa')->where('pessoa_id', $e->cliente_id)->value('nome'),
                'armador' => DB::table('armador')->where('armador_id', $e->armador_id)->value('nome'),
                'reserva' => $e->booking,
                'hbl' => $c->bl?->bl ?: ($c->bl ? 'nameless BL' : ''),
                'data_cobranca' => $c->created_at->format('d/m/Y'),
                'saida_efetiva' => $exit,
                'dif_navio' => (int) $vesselDate?->diffInDays(today()),
                'dif_cobranca' => (int) $c->created_at->diffInDays(today()),
            ];
        });

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::OpenChargesReport, ['lista' => NoticeTable::forNotice(Notice::OpenChargesReport, $rows)]);
        app(SendNoticeMail::class)($subject, $html, Notice::OpenChargesReport->recipients());

        return $charges->count();
    }
}
