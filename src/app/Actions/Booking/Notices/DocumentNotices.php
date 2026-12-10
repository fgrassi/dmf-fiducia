<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Booking\Bls\ReeferTemperature;
use App\Actions\Booking\ShipmentDocuments\MblNotice;
use App\Actions\Booking\Tracking\TrackingRecipients;
use App\Actions\Notices\BookingTags;
use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Container;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avisos de documentos da reserva do módulo cron do legado: avisoBlDireto (exportações com BL direto e saída confirmada sem o MBL
 * salvo), avisoBlOriginal (lembrete ao cliente da importação que chega daqui a 15 dias), avisoDraftArmador (deadline de draft
 * em até 5 dias, por porto e navio), avisoDeadlineDraftArmador (prontidão de draft vencendo hoje sem HBL), avisoDeadlineCartaTemperatura
 * e avisoTemperaturaReeferDivergente (digest das divergências de temperatura entre a reserva e o BL).
 *
 * Diferenças do legado: só mandam e-mail quando há reserva a listar; a prontidão de draft mostra o ETD na coluna ETD e o ETA na
 * ETA (o legado trocava os valores); o deadline de draft só lista a reserva que tem navio, como o legado, mas já não imprime o
 * porto ou o navio só com reservas canceladas ou suspensas.
 */
class DocumentNotices
{
    private const SYSTEM = 'system@dmflog.com.br';

    /** Primeira saída com BL direto que o aviso olha (antes disso o MBL não era salvo no sistema). */
    private const DIRECT_BL_SINCE = '2017-05-01';

    private const MASTER_BL_FILE = 3;

    /** @return int reservas listadas */
    public function directBlWithoutMbl(): int
    {
        if (! Notice::DirectBlWithoutMbl->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->where('impor_expor', 'e')
            ->where('bl_direto', 1)
            ->whereHas('departureConfirmations')
            ->whereDate('saida_efetiva', '<=', today()->toDateString())
            ->whereDate('saida_efetiva', '>=', self::DIRECT_BL_SINCE)
            ->whereNotIn('embarque_id', DB::table('emb_embarque_files')->where('ref_file_type', self::MASTER_BL_FILE)->select('ref_embarque'))
            ->orderByDesc('saida_efetiva')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::DirectBlWithoutMbl, $bookings);
    }

    /** @return int reservas listadas */
    public function mblApprovalPending(): int
    {
        if (! Notice::MblApprovalPending->enabled()) {
            return 0;
        }

        $bookings = EmbEmbarqueFile::query()
            ->select('emb_embarque_files.*')
            ->join('cmn_files', 'cmn_files.id', '=', 'emb_embarque_files.ref_file')
            ->where('emb_embarque_files.ref_file_type', self::MASTER_BL_FILE)
            ->where('cmn_files.status', 'n')
            ->where('cmn_files.created_at', '<=', today()->toDateString())
            ->where(fn (Builder $query) => $query->where('emb_embarque_files.ctr_instr', '<>', '1')->orWhereNull('emb_embarque_files.ctr_instr'))
            ->whereHas('embarque', fn (Builder $query) => $query->where('impor_expor', 'i'))
            ->with('embarque.cliente')
            ->orderBy('cmn_files.created_at')
            ->orderBy('emb_embarque_files.id')
            ->get()
            ->pluck('embarque')
            ->unique('embarque_id')
            ->values();

        return $this->list(Notice::MblApprovalPending, $bookings, ['logo' => MblNotice::logo()]);
    }

    /** @return int lembretes enviados */
    public function originalBlReminder(): int
    {
        if (! Notice::OriginalBlReminder->enabled()) {
            return 0;
        }

        $sent = 0;
        $bookings = Embarque::query()
            ->where('impor_expor', 'i')
            ->where('finalizado', '<>', 'c')
            ->whereDate('chegada_prevista', today()->addDays(15)->toDateString())
            ->orderBy('embarque_id')
            ->get();

        foreach ($bookings as $booking) {
            $to = collect(app(TrackingRecipients::class)($booking))->pluck('email')->map(fn ($email) => trim((string) $email))->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))->unique()->values()->all();

            if ($to === []) {
                continue;
            }

            $values = app(BookingTags::class)($booking->getKey());
            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::OriginalBlReminder, [
                ...$values,
                'invoice' => (string) $booking->invoice,
                'assunto_importador' => $values['importador'] !== '' ? ' - '.$values['importador'] : '',
            ]);

            app(SendNoticeMail::class)($subject, $html, $to, bcc: Notice::OriginalBlReminder->copies(), from: self::SYSTEM, fromName: 'DMF Logistics', replyTo: 'docimportacao@dmflog.com.br') && $sent++;
        }

        return $sent;
    }

    /** @return int reservas listadas */
    public function draftDeadline(): int
    {
        if (! Notice::DraftDeadline->enabled()) {
            return 0;
        }

        $dates = collect([0, 1, 2, 5])->map(fn (int $days) => today()->addDays($days)->toDateString());
        $bookings = Embarque::query()
            ->with(['cliente', 'armador', 'portoOrigem', 'navio'])
            ->where(fn (Builder $q) => $dates->each(fn (string $date) => $q->orWhereDate('deadline_draft_armador', $date)))
            ->whereNotNull('navio_id')
            ->whereNotIn('finalizado', ['c', 'p'])
            ->get()
            ->sortBy(fn (Embarque $b) => [mb_strtolower((string) $b->portoOrigem?->nome), $b->porto_origem_id, mb_strtolower((string) $b->navio?->nome), $b->navio_id, $b->embarque_id]);

        if ($bookings->isEmpty()) {
            return 0;
        }

        $list = $bookings->groupBy('porto_origem_id')->map(fn (Collection $port) => '<h3>Porto: '.e((string) $port->first()->portoOrigem?->nome).'</h3>'
            .$port->groupBy('navio_id')->map(fn (Collection $ship) => '<h4>Navio: '.e((string) $ship->first()->navio?->nome).'</h4><ul>'
                .$ship->map(fn (Embarque $b) => '<li>Booking: '.e($b->booking).' - Cliente: '.e((string) $b->cliente?->nome).' - Armador: '.e((string) $b->armador?->nome).' - Dead Line: '.date('d/m/Y H:i:s', strtotime($b->deadline_draft_armador)).'</li>')->implode('')
                .'</ul>')->implode(''))->implode('');

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::DraftDeadline, ['lista' => $list]);
        app(SendNoticeMail::class)($subject, $html, Notice::DraftDeadline->recipients());

        return $bookings->count();
    }

    /** @return int reservas listadas */
    public function draftReadiness(): int
    {
        if (! Notice::DraftReadiness->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(NoticeFields::BOOKING_RELATIONS)
            ->whereNotIn('finalizado', ['c', 'p'])
            ->where('impor_expor', 'e')
            ->whereDate('deadline_draft_armador', today()->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('house_bl')->orWhere('house_bl', ''))
            ->whereHas('bls')
            ->orderBy('deadline_draft_armador')
            ->orderBy('embarque_id')
            ->get();

        return $this->list(Notice::DraftReadiness, $bookings);
    }

    /** @return int reservas listadas */
    public function temperatureLetterDeadline(): int
    {
        if (! Notice::TemperatureLetterDeadline->enabled()) {
            return 0;
        }

        // na sexta-feira o aviso olha a segunda
        $date = today()->addDays(today()->isFriday() ? 3 : 1);
        $bookings = Embarque::query()->with(NoticeFields::BOOKING_RELATIONS)->whereDate('dead_line_carta_temperatura', $date->toDateString())->orderBy('embarque_id')->get();

        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::TemperatureLetterDeadline, [
            'data' => $date->format('d/m/Y'),
            'lista' => NoticeTable::forNotice(Notice::TemperatureLetterDeadline, $bookings),
        ]);
        app(SendNoticeMail::class)($subject, $html, Notice::TemperatureLetterDeadline->recipients());

        return $bookings->count();
    }

    /** @return int reservas listadas */
    public function reeferTemperatureDivergence(): int
    {
        if (! Notice::ReeferDivergence->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with('cliente')
            ->where('impor_expor', 'e')
            ->where('finalizado', '<>', 'c')
            ->whereHas('bls')
            ->whereIn('embarque_id', DB::table('mercadoria')->whereIn('tipo_container_id', Container::REEFER_TYPES)->select('embarque_id'))
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        $divergent = $bookings->mapWithKeys(fn (Embarque $b) => [$b->getKey() => app(ReeferTemperature::class)->divergences($b)])->filter();

        if ($divergent->isEmpty()) {
            return 0;
        }

        $types = DB::table('tipo_container')->pluck('nome', 'tipo_container_id');
        $list = $bookings->filter(fn (Embarque $b) => $divergent->has($b->getKey()))
            ->groupBy(fn (Embarque $b) => $b->cliente?->nome ?: 'Sem cliente')
            ->map(function (Collection $client, string $name) use ($divergent, $types) {
                $rows = $client->flatMap(fn (Embarque $b) => collect($divergent[$b->getKey()])->flatMap(fn (array $temperatures, int $type) => collect(range(0, max(count($temperatures['booking']), count($temperatures['bl'])) - 1))
                    ->map(fn (int $i) => [$b->booking, $types[$type] ?? "Tipo de container #{$type}", isset($temperatures['booking'][$i]) ? $temperatures['booking'][$i].'°' : '(não informado)', isset($temperatures['bl'][$i]) ? $temperatures['bl'][$i].'°' : '(não informado)'])));

                return '<h3>'.e($name).'</h3>'.NoticeTable::html(['Reserva', 'Equipamento', 'Temperatura Reserva', 'Temperatura BL'], $rows);
            })->implode('');

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ReeferDivergence, ['lista' => $list]);
        app(SendNoticeMail::class)($subject, $html, Notice::ReeferDivergence->recipients());

        return $divergent->count();
    }

    /**
     * @param  Collection<int, Embarque>  $bookings
     * @param  array<string, string>  $values
     * @return int linhas listadas
     */
    private function list(Notice $notice, Collection $bookings, array $values = []): int
    {
        if ($bookings->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => NoticeTable::forNotice($notice, $bookings), ...$values]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());

        return $bookings->count();
    }

    private function date(?string $date): string
    {
        return filled($date) && ! str_starts_with($date, '0000') ? date('d/m/Y', strtotime($date)) : '';
    }
}
