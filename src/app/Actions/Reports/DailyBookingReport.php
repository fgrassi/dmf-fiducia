<?php

namespace App\Actions\Reports;

use App\Actions\Booking\Documents\BillingInstruction;
use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\ConsultaCnpj;
use App\Models\Embarque;
use App\Models\Mercadoria;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/enviaRelReservasExp e enviaRelReservasImp (legado): o relatório das reservas cadastradas hoje, com marítimas, aéreas, seguros
 * (só importação) e os cancelamentos do dia. Cada execução lista só o que ainda não saiu em um relatório de hoje
 * (cmn_daily_booking_report); depois das 19h é o relatório final e só sai se houve reserva nova.
 *
 * Diferenças do legado: a reserva só é marcada como relatada depois que o e-mail sai (o legado marcava antes, e uma falha de envio
 * a perdia); a seção de cancelados vazia diz "Nenhum cancelamento hoje" (o legado dizia "Nenhum seguro realizado hoje").
 */
class DailyBookingReport
{
    private const FINAL_HOUR = 19;

    private const MARITIME = 'm';

    private const AIR = 'a';

    private const INSURANCE = 's';

    /** @return int reservas novas listadas */
    public function export(): int
    {
        return $this->send(Notice::DailyExportReport, 'e', [
            ['type' => self::MARITIME, 'title' => 'MARITIMO', 'empty' => 'Nenhum embarque marítimo realizado hoje', 'columns' => [
                'Cliente' => 'client', 'Armador' => 'carrier', 'Destino' => 'destination', 'Destino Final' => 'delivery', 'Agente' => 'agent', 'Network' => 'network',
                'Ctr' => 'equipment', 'Vendedor' => 'seller', 'Responsável' => 'owner', 'Consulta CNPJ' => 'cnpj',
            ]],
            ['type' => self::AIR, 'title' => 'AEREO', 'empty' => 'Nenhum embarque aéreo realizado hoje', 'columns' => [
                'Cliente' => 'client', 'Cia Aérea' => 'airline', 'Destino' => 'destination', 'Agente' => 'agent', 'Network' => 'network',
                'Ctr' => 'equipment', 'Vendedor' => 'seller', 'Responsável' => 'owner', 'Consulta CNPJ' => 'cnpj',
            ]],
        ], [
            'Cliente' => 'client', 'Armador' => 'carrier', 'Origem' => 'origin', 'Destino' => 'destination', 'Agente' => 'agent', 'Network' => 'network',
            'Ctr' => 'equipment', 'Vendedor' => 'seller', 'Usuário' => 'user', 'Justificativa' => 'justification',
        ]);
    }

    /** @return int reservas novas listadas */
    public function import(): int
    {
        return $this->send(Notice::DailyImportReport, 'i', [
            ['type' => self::MARITIME, 'title' => 'MARITIMO', 'empty' => 'Nenhum embarque marítimo realizado hoje', 'columns' => [
                'Cliente' => 'client', 'Armador' => 'carrier', 'Origem' => 'origin', 'Agente' => 'agent', 'Network' => 'network',
                'Ctr' => 'equipment', 'Vendedor' => 'seller', 'Responsável' => 'owner', 'Consulta CNPJ' => 'cnpj',
            ]],
            ['type' => self::AIR, 'title' => 'AEREO', 'empty' => 'Nenhum embarque aéreo realizado hoje', 'columns' => [
                'Cliente' => 'client', 'Cia Aerea' => 'airline', 'Destino' => 'destination', 'Agente' => 'agent', 'Network' => 'network',
                'Equipamento' => 'equipment', 'Vendedor' => 'seller', 'Responsável' => 'owner', 'Consulta CNPJ' => 'cnpj',
            ]],
            ['type' => self::INSURANCE, 'title' => 'SEGURO', 'empty' => 'Nenhum seguro realizado hoje', 'columns' => [
                'Cliente' => 'client', 'Despachante' => 'broker', 'Destino' => 'destination', 'Equipamento' => 'equipment', 'Responsável' => 'owner', 'Consulta CNPJ' => 'cnpj',
            ]],
        ], [
            'Cliente' => 'client', 'Armador' => 'carrier', 'Origem' => 'origin', 'Agente' => 'agent', 'Network' => 'network',
            'Ctr' => 'equipment', 'Vendedor' => 'seller', 'Usuário' => 'user', 'Justificativa' => 'justification',
        ]);
    }

    /**
     * @param  list<array{type: string, title: string, empty: string, columns: array<string, string>}>  $sections
     * @param  array<string, string>  $cancelledColumns
     */
    private function send(Notice $notice, string $operation, array $sections, array $cancelledColumns): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        $html = '';
        $reported = collect();

        foreach ($sections as $section) {
            $bookings = $this->newBookings($operation, $section['type']);
            $reported = $reported->merge($bookings->modelKeys());
            $html .= ($html === '' ? '' : '<br/>').($bookings->isEmpty() ? "<p>{$section['empty']}</p>" : $this->section($section, $bookings));
        }

        if ($reported->isEmpty() && now()->hour >= self::FINAL_HOUR) {
            return 0;
        }

        if ($reported->isNotEmpty()) {
            $html .= $this->cancelled($operation, $cancelledColumns);
        }

        [$subject, $body] = app(RenderNoticeEmail::class)($notice, ['data' => today()->format('d/m/Y'), 'data_hora' => now()->format('d/m/Y H:i'), 'lista' => $html]);

        if (app(SendNoticeMail::class)($subject, $body, $notice->recipients())) {
            DB::table('cmn_daily_booking_report')->insert($reported->map(fn (int $id) => ['ref_booking' => $id, 'created_at' => today()->toDateString()])->all());
        }

        return $reported->count();
    }

    /** @return Collection<int, Embarque> as cadastradas hoje, ainda fora de um relatório de hoje */
    private function newBookings(string $operation, string $type): Collection
    {
        return Embarque::query()
            ->with(array_merge(NoticeFields::BOOKING_RELATIONS, ['ciaAerea', 'vendedor', 'cliente', 'goods.equipment']))
            ->where('impor_expor', $operation)
            ->whereDate('dteCadastro', today()->toDateString())
            ->whereNotIn('embarque_id', DB::table('cmn_daily_booking_report')->whereDate('created_at', today()->toDateString())->select('ref_booking'))
            ->where('tipo_embarque', $type)
            ->where('finalizado', '<>', 'c')
            ->orderBy('embarque_id')
            ->get();
    }

    /**
     * @param  array{type: string, title: string, empty: string, columns: array<string, string>}  $section
     * @param  Collection<int, Embarque>  $bookings
     */
    private function section(array $section, Collection $bookings): string
    {
        $totals = ['containers' => 0, 'kg' => 0.0, 'm3' => 0.0];
        $rows = $bookings->map(function (Embarque $booking) use ($section, &$totals) {
            return $this->row($booking, $section['columns'], $totals);
        });
        $summary = match ($section['type']) {
            self::MARITIME => "{$bookings->count()} bookings -> {$totals['containers']} ctrs",
            self::AIR => "{$bookings->count()} bookings -> ".round($totals['m3'], 2).' m3 / '.round($totals['kg'], 2).' kgs',
            default => "{$bookings->count()} bookings",
        };

        return "<table cellpadding=0 cellspacing=0 border=0><tr><th>{$section['title']}</th></tr><tr><th>Total: </th><td> {$summary}</td></tr></table>".$this->table(array_keys($section['columns']), $rows);
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array{containers: int, kg: float, m3: float}  $totals
     * @return list<string|null>
     */
    private function row(Embarque $booking, array $columns, array &$totals): array
    {
        $cells = [
            'client' => $booking->cliente?->nome,
            'carrier' => $booking->armador?->nome,
            'airline' => $booking->ciaAerea?->name,
            'origin' => $booking->portoOrigem?->nome,
            'destination' => $booking->portoDestino?->nome,
            'delivery' => app(BillingInstruction::class)->delivery($booking),
            'agent' => $booking->agente?->nome,
            'network' => $booking->agente?->network_id ? DB::table('network')->where('network_id', $booking->agente->network_id)->value('nome') : '',
            'equipment' => $this->equipment($booking, $totals),
            'seller' => $this->initialAndSurname($booking->vendedor?->nome),
            'owner' => $this->initialAndSurname($booking->de),
            'cnpj' => $booking->cliente ? ConsultaCnpj::LABELS[$booking->cliente->cnpjStatus()] ?? '' : '',
            'broker' => $booking->despachante_id ? DB::table('despachante')->where('despachante_id', $booking->despachante_id)->value('nome') : '',
        ];

        return array_map(fn (string $key) => $cells[$key] ?? '', array_values($columns));
    }

    /**
     * O equipamento da reserva: LCL e aéreo mostram peso ou cubagem (o maior), os demais "quantidade*tipo", ou "Consolidado".
     *
     * @param  array{containers: int, kg: float, m3: float}  $totals
     */
    private function equipment(Embarque $booking, array &$totals): string
    {
        $number = fn (float $value): string => number_format($value, 2, ',', '.');
        $air = $booking->tipo_embarque === self::AIR;

        return $booking->goods->map(function (Mercadoria $item) use (&$totals, $number, $air, $booking) {
            $weight = (float) $item->gross_weight;
            $volume = (float) $item->cubature;

            if ($booking->tipo_embarque === self::INSURANCE) {
                $totals['containers'] += (int) $item->quantidade;

                return $item->quantidade.'*'.$item->equipment?->nome;
            }

            if ($air || $item->equipment?->tipo === 'lcl') {
                $byWeight = ($air ? $weight : $weight / 1000) > $volume;
                $byWeight ? $totals['kg'] += max($weight, 0) : $totals['m3'] += max($volume, 0);

                return $byWeight ? $number($weight).' /kg' : $number($volume).' /m3';
            }

            if ($booking->consolidado !== 's') {
                $totals['containers'] += (int) $item->quantidade;

                return $item->quantidade.'*'.$item->equipment?->nome;
            }

            return 'Consolidado';
        })->implode(' + ');
    }

    /** Os cancelamentos do dia (evento "c" no rastreamento de hoje), com quem cancelou e a justificativa. */
    private function cancelled(string $operation, array $columns): string
    {
        $bookings = Embarque::query()
            ->with(array_merge(NoticeFields::BOOKING_RELATIONS, ['vendedor', 'cliente', 'goods.equipment']))
            ->where('impor_expor', $operation)
            ->where('finalizado', 'c')
            ->whereIn('embarque_id', DB::table('rastreamento')->where('evento', 'c')->whereDate('created_at', today()->toDateString())->select('ref_embarque'))
            ->orderBy('embarque_id')
            ->get();

        if ($bookings->isEmpty()) {
            return '<br/><p>Nenhum cancelamento hoje</p>';
        }

        $totals = ['containers' => 0, 'kg' => 0.0, 'm3' => 0.0];
        $rows = $bookings->map(function (Embarque $booking) use ($columns, &$totals) {
            $event = DB::table('rastreamento as r')
                ->leftJoin('usuario as u', 'u.usuario_id', '=', 'r.created_by')
                ->where('r.ref_embarque', $booking->getKey())
                ->where('r.evento', 'c')
                ->orderByDesc('r.id')
                ->first(['r.historico', 'u.nome']);
            $cells = [
                'user' => $event?->nome,
                'justification' => new HtmlString(nl2br(e((string) $event?->historico))),
            ];
            $bookingCells = array_combine(array_values($columns), $this->row($booking, $columns, $totals));

            return array_map(fn (string $key) => $cells[$key] ?? $bookingCells[$key], array_values($columns));
        });

        return "<br/><table cellpadding=0 cellspacing=0 border=0><tr><th>CANCELADOS (hoje)</th></tr><tr><th>Total: </th><td> {$bookings->count()} bookings</td></tr></table>".$this->table(array_keys($columns), $rows);
    }

    /**
     * @param  list<string>  $titles
     * @param  Collection<int, array<int, mixed>>  $rows
     */
    private function table(array $titles, Collection $rows): string
    {
        return NoticeTable::html(
            $titles,
            $rows,
            'cellpadding=0 cellspacing=0 border=1 width=100%',
            [],
            array_keys($titles),
            fn (string $title) => '<th bgcolor="#eceef1">'.e($title).'</th>',
            true,
        );
    }

    /** DmfUtil::InicialSobrenome (legado): "Maria da Silva" vira "M. Silva". */
    private function initialAndSurname(?string $name): string
    {
        if (blank($name)) {
            return '';
        }

        $parts = explode(' ', $name);

        return mb_substr($parts[0], 0, 1).'. '.end($parts);
    }
}
