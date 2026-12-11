<?php

namespace App\Actions\Partners;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * cron/wsPowerTrade (legado): os eventos de um dia (padrão: ontem) das importações da POWER TRADE IMPORTS que a Power Trade consulta
 * com um token: rastreamentos enviados, confirmações de embarque e de chegada.
 *
 * Diferença do legado: a descrição da confirmação de chegada vem do próprio evento (o legado usava a do último embarque listado antes).
 */
class PowerTradeEvents
{
    private const IMPORTER = 15411;

    private const DEPARTURE_PHRASES = [82, 5];

    private const ARRIVAL_PHRASE = 33;

    /** @return list<array{referencia: ?string, data: ?string, descricao: ?string, info: ?string}> */
    public function __invoke(?string $date = null): array
    {
        $day = $date ? Carbon::parse($date)->toDateString() : today()->subDay()->toDateString();

        $tracking = DB::table('rastreamento as r')
            ->join('embarque as e', 'e.embarque_id', '=', 'r.ref_embarque')
            ->where('e.pessoa_id_importador', self::IMPORTER)
            ->where('e.finalizado', 'n')
            ->whereDate('r.created_at', $day)
            ->orderBy('r.created_at')
            ->orderBy('r.id')
            ->get(['e.invoice', 'r.created_at', 'r.assunto', 'r.historico'])
            ->map(fn (object $row) => $this->event($row->invoice, $row->created_at, $row->assunto, $row->historico));

        $departures = $this->events('n', self::DEPARTURE_PHRASES, $day)
            ->map(fn (object $row) => $this->event($row->invoice, $row->dteEmbarque, 'Confirmação de Embarque', $row->descr));

        $arrivals = $this->events('s', [self::ARRIVAL_PHRASE], $day)
            ->map(fn (object $row) => $this->event($row->invoice, $row->data_reg, 'Confirmação de Chegada', $row->descr));

        return $tracking->merge($departures)->merge($arrivals)->values()->all();
    }

    /** @param  list<int>  $phrases */
    private function events(string $status, array $phrases, string $day)
    {
        return DB::table('transborda as t')
            ->join('embarque as e', 'e.embarque_id', '=', 't.embarque_id')
            ->where('e.pessoa_id_importador', self::IMPORTER)
            ->where('e.finalizado', $status)
            ->whereIn('t.ref_frase_transborda', $phrases)
            ->whereDate('t.data_reg', $day)
            ->orderBy('t.transborda_id')
            ->get(['e.invoice', 't.data_reg', 't.dteEmbarque', 't.descr']);
    }

    /** @return array{referencia: ?string, data: ?string, descricao: ?string, info: ?string} */
    private function event(?string $reference, ?string $date, ?string $description, ?string $info): array
    {
        return ['referencia' => $reference, 'data' => $date, 'descricao' => $description, 'info' => $info];
    }
}
