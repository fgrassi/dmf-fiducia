<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Booking\Tracking\TrackingRecipients;
use App\Actions\Notices\BookingTags;
use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Avisos de carga perigosa (IMO) das importações do módulo cron do legado:
 * - avisoImo: ao cliente, com a instrução e os arquivos do armador, das reservas com chegada em até 15 dias, saída confirmada e
 *   controle IMO ainda não marcado "s";
 * - avisoImoArmador: ao documental, as reservas com IMO ok cujos documentos não foram enviados ao armador ou não tiveram o recebimento confirmado;
 * - avisoDocumentosImo: ao TI, as reservas cadastradas hoje com carga perigosa cujo armador não tem instrução ou arquivos IMO;
 * - verificaDocumentosArmadorImo: ao documental, os armadores sem arquivos que têm reserva IMO em andamento.
 *
 * Diferenças do legado: só mandam e-mail quando há o que listar (o aviso dos armadores ao TI saía vazio todo dia) e os arquivos do
 * armador que sumiram do disco são ignorados em vez de derrubar o envio.
 */
class ImoNotices
{
    private const SYSTEM = 'system@dmflog.com.br';

    private const ARRIVAL_DAYS = 15;

    private const DUFRIO = 6225;

    /** @return int e-mails enviados aos clientes */
    public function cargoWarning(): int
    {
        if (! Notice::ImoDocuments->enabled()) {
            return 0;
        }

        $sent = 0;
        $bookings = Embarque::query()
            ->with(['cliente', 'exportador'])
            ->where('impor_expor', 'i')
            ->where('controle_imo', '<>', 's')
            ->whereNotNull('chegada_prevista')
            ->where('chegada_prevista', '<=', today()->addDays(self::ARRIVAL_DAYS)->toDateString())
            ->whereHas('departureConfirmations')
            ->whereIn('embarque_id', $this->dangerousGoods())
            ->whereIn('armador_id', DB::table('armador_arquivo_carga_perigosa')->select('armador_id'))
            ->orderBy('embarque_id')
            ->get();

        foreach ($bookings as $booking) {
            $carrier = DB::table('armador')->where('armador_id', $booking->armador_id)->first();
            $files = DB::table('armador_arquivo_carga_perigosa')->where('armador_id', $booking->armador_id)->orderBy('armador_arquivo_carga_perigosa')->pluck('nome_arquivo')
                ->filter(fn (?string $name) => filled($name) && Storage::disk('tracking_uploads')->exists("armador/imo/{$name}"))
                ->mapWithKeys(fn (string $name) => [Storage::disk('tracking_uploads')->path("armador/imo/{$name}") => $name])->all();
            $contacts = collect(app(TrackingRecipients::class)($booking))->pluck('email')->map(fn ($email) => trim((string) $email))->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))->unique()->values()->all();
            $team = Notice::ImoDocuments->copies();

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ImoDocuments, [
                ...app(BookingTags::class)($booking->getKey()),
                'identificacao' => $booking->cliente_id === self::DUFRIO ? "DUFRIO - {$booking->exportador?->nome} - PI nr.: {$booking->invoice}" : (string) $booking->cliente?->nome,
                'invoice' => (string) $booking->invoice,
                'exportador' => (string) $booking->exportador?->nome,
                'bls' => '<ul>'.DB::table('bl')->where('embarque_id', $booking->getKey())->orderBy('bl_id')->pluck('bl')->map(fn ($bl) => '<li>'.e($bl).'</li>')->implode('').'</ul>',
                'instrucao' => nl2br(e((string) $carrier?->instrucao_imo)),
            ]);

            // o documental recebe junto; sem nenhum contato válido, recebe sozinho
            $sent += (int) app(SendNoticeMail::class)($subject, $html, $contacts ?: $team, cc: $contacts ? $team : [], from: self::SYSTEM, fromName: 'DMF Logistics', attachments: $files);
        }

        return $sent;
    }

    /** @return int reservas listadas */
    public function carrierControl(): int
    {
        if (! Notice::ImoCarrierControl->enabled()) {
            return 0;
        }

        $open = Embarque::query()->with('armador')->where('controle_imo', 's')->whereNotIn('finalizado', ['c', 'e'])->orderBy('embarque_id');
        $notSent = (clone $open)->where(fn (Builder $q) => $q->whereDoesntHave('imos')->orWhereHas('imos', fn (Builder $imo) => $imo->whereNull('envio_imo_armador')))->get();
        $notConfirmed = (clone $open)->whereHas('imos', fn (Builder $imo) => $imo->whereNotNull('envio_imo_armador')->whereNull('confirmacao_imo_armador'))->get();

        if ($notSent->isEmpty() && $notConfirmed->isEmpty()) {
            return 0;
        }

        $list = fn (Collection $bookings) => '<ul>'.($bookings->isEmpty() ? '<li><i>Nenhuma Reserva</i></li>' : $bookings->map(fn (Embarque $b) => '<li>'.e("{$b->booking} - {$b->armador?->nome}").'</li>')->implode('')).'</ul>';
        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ImoCarrierControl, ['envio' => $list($notSent), 'confirmacao' => $list($notConfirmed)]);
        app(SendNoticeMail::class)($subject, $html, Notice::ImoCarrierControl->recipients());

        return $notSent->count() + $notConfirmed->count();
    }

    /** @return int reservas listadas */
    public function carrierWithoutInstructions(): int
    {
        if (! Notice::CarrierWithoutImoFiles->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->whereIn('embarque_id', $this->dangerousGoods())
            ->whereIn('armador_id', DB::table('armador')->select('armador_id'))
            ->whereDate('dteCadastro', today()->toDateString())
            ->where('finalizado', '<>', 'c')
            ->orderBy('embarque_id')
            ->get()
            ->filter(fn (Embarque $b) => strlen((string) $b->armador->instrucao_imo) < 1 || ! $this->hasImoFiles($b->armador_id));

        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::CarrierWithoutImoFiles, ['lista' => NoticeTable::forNotice(Notice::CarrierWithoutImoFiles, $bookings)]);
        app(SendNoticeMail::class)($subject, $html, Notice::CarrierWithoutImoFiles->recipients());

        return $bookings->count();
    }

    /** @return int armadores listados */
    public function carriersWithoutFiles(): int
    {
        if (! Notice::CarriersWithoutImoFiles->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['armador', 'cliente', 'portoDestino', 'navio'])
            ->where('impor_expor', 'i')
            ->where('controle_imo', '<>', 's')
            ->whereNotIn('finalizado', ['c', 'e'])
            ->whereIn('embarque_id', $this->dangerousGoods())
            ->whereIn('armador_id', DB::table('armador')->select('armador_id'))
            ->get()
            ->reject(fn (Embarque $b) => $this->hasImoFiles($b->armador_id))
            ->sortBy(fn (Embarque $b) => [mb_strtolower((string) $b->armador->nome), $b->armador_id, (string) $b->chegada_prevista, $b->embarque_id])
            ->groupBy('armador_id');

        if ($bookings->isEmpty()) {
            return 0;
        }

        $list = '<ul>'.$bookings->map(fn (Collection $carrier) => '<li>'.e($carrier->first()->armador->nome).'<ul>'
            .$carrier->map(fn (Embarque $b) => '<li>'.e($b->booking).'<ul><li>ETA: '.($b->chegada_prevista ? date('d/m/Y', strtotime($b->chegada_prevista)) : '').'</li><li>Cliente: '.e((string) $b->cliente?->nome).'</li><li>Destino: '.e((string) $b->portoDestino?->nome).'</li><li>Navio: '.e((string) $b->navio?->nome).'</li></ul></li>')->implode('')
            .'</ul></li>')->implode('').'</ul>';
        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::CarriersWithoutImoFiles, ['lista' => $list]);
        app(SendNoticeMail::class)($subject, $html, Notice::CarriersWithoutImoFiles->recipients());

        return $bookings->count();
    }

    /** Reservas com alguma mercadoria de carga perigosa. */
    private function dangerousGoods(): QueryBuilder
    {
        return DB::table('mercadoria')->where('carga_perigosa', 1)->select('embarque_id');
    }

    private function hasImoFiles(?int $carrierId): bool
    {
        return DB::table('armador_arquivo_carga_perigosa')->where('armador_id', $carrierId)->exists();
    }
}
