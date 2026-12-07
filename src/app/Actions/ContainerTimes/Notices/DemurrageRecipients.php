<?php

namespace App\Actions\ContainerTimes\Notices;

use App\Actions\Booking\SellerRestriction;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;

/**
 * Embarque::getContatosDemurrage (legado): quem recebe o aviso de demurrage da reserva. O vendedor (se recebe avisos e pode ver a
 * reserva), os contatos de cliente, importador, notify e shipper que marcaram "receber avisos de demurrage" e estão ativos, e
 * os contatos de despachante, trading e assessoria do cliente do tipo "t" (tracking) ou "a" (todos).
 */
class DemurrageRecipients
{
    /** @return list<string> e-mails válidos, sem repetir */
    public function __invoke(Embarque $booking): array
    {
        $emails = collect();
        $seller = DB::table('vendedor')->where('vendedor_id', $booking->vendedor_id)->first();

        if ($seller && $seller->receber_avisos === 's' && filled($seller->email) && app(SellerRestriction::class)($booking)) {
            $emails->push($seller->email);
        }

        foreach (['embarque_contato_cliente', 'embarque_contato_importador', 'embarque_contato_notify', 'embarque_contato'] as $table) {
            $emails = $emails->merge(DB::table("{$table} as ec")
                ->join('usuario as u', 'u.usuario_id', '=', 'ec.usuario_id')
                ->where('ec.embarque_id', $booking->getKey())
                ->where('u.receber_avisos_demurrage', 's')
                ->where('u.status', 1)
                ->pluck('u.email'));
        }

        if ($booking->despachante_id) {
            $emails = $emails->merge(DB::table('pessoa_contato_despachante as l')
                ->join('despachante_contato as c', 'c.id', '=', 'l.despachante_contato_id')
                ->where('l.pessoa_id', $booking->cliente_id)
                ->where('l.despachante_id', $booking->despachante_id)
                ->where('c.status', 1)
                ->whereIn('l.tipo', ['t', 'a'])
                ->pluck('c.email'));
        }

        foreach ([['trading_id', 'pessoa_contato_trading', 'trading_contato', 'trading_contato_id'], ['assessoria_id', 'pessoa_contato_assessoria', 'assessoria_contato', 'assessoria_contato_id']] as [$column, $link, $contacts, $key]) {
            if ($booking->{$column}) {
                $emails = $emails->merge(DB::table("{$link} as l")
                    ->join("{$contacts} as c", "c.{$key}", '=', "l.{$key}")
                    ->where('l.pessoa_id', $booking->cliente_id)
                    ->where("l.{$column}", $booking->{$column})
                    ->where('c.status', 1)
                    ->whereIn('l.tipo', ['t', 'a'])
                    ->pluck('c.email'));
            }
        }

        return $emails->map(fn ($email) => trim((string) $email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }
}
