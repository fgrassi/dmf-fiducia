<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Despachante;
use App\Models\Embarque;
use App\Models\Pessoa;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de cadastro e datas do módulo cron do legado: validadeCeMercanteAgente (registro no Mercante do agente expirando em 60
 * dias), verificaEtaDesejado (ETA previsto 4 dias ou mais depois do desejado) e verificaDmfBroker (despachante sem dados de
 * contato em reserva de importação cadastrada hoje). Mandam e-mail só quando há linha a listar.
 */
class RegistrationNotices
{
    private const MERCANTE_DAYS = 60;

    private const MERCANTE_BOOKING_DAYS = 10;

    private const ETA_TOLERANCE_DAYS = 3;

    /** @return int reservas listadas nos e-mails (um por despachante, mais o das reservas sem despachante) */
    public function mercanteMissing(): int
    {
        if (! Notice::MercanteMissing->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['portoDestino', 'despachanteDmf.contacts'])
            ->whereBetween('chegada_prevista', [today()->toDateString(), today()->addDays(self::MERCANTE_BOOKING_DAYS)->toDateString()])
            ->where(fn (Builder $query) => $query->whereNull('ce_mercante')->orWhere('ce_mercante', ''))
            ->where('tipo_embarque', 'm')
            ->where('impor_expor', 'i')
            ->where('finalizado', '<>', 'c')
            ->orderBy('porto_destino_id')
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        foreach ($bookings->groupBy(fn (Embarque $booking) => $booking->despachante_dmf_id ?: 0) as $group) {
            $broker = $group->first()->despachanteDmf;
            $rows = $group->map(fn (Embarque $booking) => [
                'pod' => $booking->portoDestino?->nome,
                'reserva' => $booking->booking,
                'eta' => $this->date($booking->chegada_prevista),
                'ultimo_tracking' => $this->date($booking->trackings()->where('descr', 'not like', 'INFORMAMOS QUE O CE MERCANTE REFERENTE%')->orderByDesc('transborda_id')->first()?->data_reg?->toDateString()),
            ]);
            $recipients = collect(Notice::MercanteMissing->recipients())
                ->when($broker, fn (Collection $to) => $to
                    ->push($broker->email)
                    ->merge($broker->contacts->where('tipo', 'd')->where('status', 1)->pluck('email')))
                ->filter(fn (?string $email) => filled($email))
                ->unique()
                ->values()
                ->all();

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::MercanteMissing, [
                'despachante' => $broker?->nome ?? 'Despachante não definido',
                'lista' => NoticeTable::forNotice(Notice::MercanteMissing, $rows),
            ]);
            app(SendNoticeMail::class)($subject, $html, $recipients);
        }

        return $bookings->count();
    }

    /** @return int agentes listados */
    public function mercanteValidity(): int
    {
        if (! Notice::MercanteValidity->enabled()) {
            return 0;
        }

        $rows = Pessoa::query()
            ->whereNotNull('data_validade_mercante')
            ->whereBetween('data_validade_mercante', [today()->toDateString(), today()->addDays(self::MERCANTE_DAYS)->toDateString()])
            ->orderBy('data_validade_mercante')
            ->orderBy('pessoa_id')
            ->get()
            ->map(fn (Pessoa $agent) => ['agente' => $agent->nome, 'validade' => $this->date($agent->data_validade_mercante)]);

        return $this->list(Notice::MercanteValidity, $rows);
    }

    /** @return int reservas listadas */
    public function desiredEtaMismatch(): int
    {
        if (! Notice::DesiredEtaMismatch->enabled()) {
            return 0;
        }

        $rows = Embarque::query()
            ->with(['cliente', 'armador'])
            ->whereNull('chegada_efetiva')
            ->where('finalizado', '<>', 'c')
            ->whereNotNull('chegada_desejada')
            ->whereColumn('chegada_prevista', '>', 'chegada_desejada')
            ->orderBy('embarque_id')
            ->get()
            ->filter(fn (Embarque $booking) => Carbon::parse(substr($booking->chegada_desejada, 0, 10))->diffInDays(Carbon::parse(substr($booking->chegada_prevista, 0, 10))) > self::ETA_TOLERANCE_DAYS)
            ->map(fn (Embarque $booking) => [
                'cliente' => $booking->cliente?->nome,
                'reserva' => $booking->booking,
                'invoice' => $booking->invoice,
                'armador' => $booking->armador?->nome,
                'etd' => $this->date($booking->saida_efetiva ?: $booking->saida_prevista).($booking->saida_efetiva ? ' ✓' : ''),
                'eta' => $this->date($booking->chegada_prevista),
                'eta_desejado' => $this->date($booking->chegada_desejada),
            ]);

        return $this->list(Notice::DesiredEtaMismatch, $rows);
    }

    /** @return int despachantes listados */
    public function brokerWithoutContact(): int
    {
        if (! Notice::BrokerWithoutContact->enabled()) {
            return 0;
        }

        $rows = Despachante::query()
            ->where(fn (Builder $query) => $query->whereNull('dados_contato')->orWhere('dados_contato', ''))
            ->whereIn('despachante_id', DB::table('embarque')
                ->whereDate('dteCadastro', today()->toDateString())
                ->where('impor_expor', 'i')
                ->where('finalizado', '<>', 'c')
                ->select('despachante_dmf_id'))
            ->orderBy('nome')
            ->get()
            ->map(fn (Despachante $broker) => ['nome' => $broker->nome]);

        return $this->list(Notice::BrokerWithoutContact, $rows);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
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
