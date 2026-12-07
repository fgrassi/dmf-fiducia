<?php

namespace App\Actions\Cobranca\Nfse;

use App\Actions\Notices\NoticeTable;
use App\Enums\Alert;
use App\Models\Embarque;
use App\Models\FinCharges;
use Illuminate\Support\Facades\DB;

/**
 * enviarAlertaNfseGeracaoCobranca (legado): avisa (por padrão o financeiro, cópia para chamado@) das NFS-e que não saíram
 * na geração/recálculo da IC. Sem número de cobrança, a IC nem foi gerada (tomador inválido).
 *
 * @phpstan-type Row array{charge:?int, booking:string, bl:string, client:string, error:string}
 */
class NfseAlert
{
    /** @return Row */
    public static function row(FinCharges $charge, string $error): array
    {
        $bl = $charge->ref_bl ? (string) DB::table('bl')->where('bl_id', $charge->ref_bl)->value('bl') : '';

        return ['charge' => $charge->id] + self::bookingRow($charge->embarque, $bl, $error);
    }

    /** @return Row linha sem IC (a cobrança não foi gerada) */
    public static function bookingRow(Embarque $embarque, string $bl, string $error): array
    {
        return [
            'charge' => null,
            'booking' => (string) $embarque->booking,
            'bl' => $bl,
            'client' => (string) DB::table('pessoa')->where('pessoa_id', $embarque->cliente_id)->value('nome'),
            'error' => $error,
        ];
    }

    /** @param  list<Row>  $rows */
    public function __invoke(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        Alert::NfseNotIssued->sendTemplate([
            'quantidade' => count($rows),
            'lista' => NoticeTable::forNotice(Alert::NfseNotIssued, collect($rows)->map(fn (array $r) => [...$r, 'charge' => $r['charge'] ?? '—'])),
        ]);
    }
}
