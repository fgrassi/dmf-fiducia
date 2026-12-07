<?php

namespace App\Actions\Cobranca\Notices;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Cobranca\ChargeStatus;
use App\Enums\Notice;
use App\Models\FinCharges;
use Illuminate\Support\Facades\DB;

/**
 * cron/avisoCobrancaAbertaImpo (legado): ao financeiro, as ICs de importação geradas há exatamente 7 dias e ainda em aberto
 * (sem seguro, handling nem clientes com boleto). O legado só listava a última IC (sobrescrevia a linha); aqui vão todas.
 */
class OpenImportChargesNotice
{
    /** @return int ICs listadas */
    public function __invoke(): int
    {
        if (! Notice::OpenImportCharges->enabled()) {
            return 0;
        }

        $charges = FinCharges::with('embarque', 'bl')
            ->where('status', ChargeStatus::Open)
            ->whereDate('created_at', today()->subDays(7))
            ->whereHas('embarque', fn ($q) => $q
                ->where('impor_expor', 'i')
                ->whereNotIn('tipo_embarque', ['s', 'h'])
                ->whereNotIn('cliente_id', DB::table('fin_clients_boleto')->whereNotNull('ref_client')->select('ref_client')))
            ->orderBy('id')
            ->get();

        if ($charges->isEmpty()) {
            return 0;
        }

        $rows = $charges->map(fn (FinCharges $c) => [
            'reserva' => $c->embarque->booking,
            'cliente' => DB::table('pessoa')->where('pessoa_id', $c->embarque->cliente_id)->value('nome'),
            'data' => $c->created_at->format('d/m/Y'),
            'armador' => DB::table('armador')->where('armador_id', $c->embarque->armador_id)->value('nome'),
            'hbl' => $c->bl?->bl,
        ]);

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::OpenImportCharges, [
            'lista' => NoticeTable::forNotice(Notice::OpenImportCharges, $rows),
        ]);

        app(SendNoticeMail::class)($subject, $html, Notice::OpenImportCharges->recipients());

        return $charges->count();
    }
}
