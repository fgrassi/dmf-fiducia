<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\ObservacaoEmbarque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/relatorioInstrucaoEspecialEmbarque, relatorioObservacoesEmbarque e relatorioPreAviso (legado): três relatórios diários das
 * reservas de exportação. As duas listas de reservas saem mesmo vazias; o das observações só sai se houve observação hoje.
 */
class ExportBookingReports
{
    /** @return int reservas listadas */
    public function specialInstructions(): int
    {
        if (! Notice::SpecialInstructionsReport->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['exportador', 'importador', 'portoOrigem', 'portoDestino'])
            ->where('impor_expor', 'e')
            ->where('finalizado', '<>', 'c')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('instrucao_especial_embarque')->whereColumn('instrucao_especial_embarque.embarque_id', 'embarque.embarque_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('departure_confirmation')->whereColumn('departure_confirmation.ref_embarque', 'embarque.embarque_id'))
            ->orderBy('saida_prevista')
            ->orderBy('embarque_id')
            ->get();

        $rows = $bookings->map(fn (Embarque $booking) => [
            $booking->booking,
            $booking->exportador?->nome,
            $booking->importador?->nome,
            $booking->portoOrigem?->nome,
            $booking->portoDestino?->nome,
            new HtmlString(nl2br(e((string) $booking->specialInstruction()?->instrucao))),
        ]);

        $table = NoticeTable::html(['Reserva', 'Exportador', 'Importador', 'Origem', 'Destino', 'Instrução Especial'], $rows, 'border="1"');
        $bookings->isEmpty() && $table = '<table border="1"><tr><td>Nenhuma reserva com instrução especial cadastrada</td></tr></table>';

        $this->send(Notice::SpecialInstructionsReport, ['lista' => new HtmlString($table)]);

        return $bookings->count();
    }

    /** @return int observações listadas */
    public function remarks(): int
    {
        if (! Notice::BookingRemarksReport->enabled()) {
            return 0;
        }

        $remarks = ObservacaoEmbarque::query()
            ->with(['booking', 'author'])
            ->whereDate('created_at', today()->toDateString())
            ->orderBy('observacoes_embarque_id')
            ->get();

        if ($remarks->isEmpty()) {
            return 0;
        }

        $rows = $remarks->map(fn (ObservacaoEmbarque $remark) => [
            $remark->booking?->booking,
            new HtmlString(nl2br(e((string) $remark->mensagem))),
            $remark->author?->nome,
            $remark->created_at->format('d/m/Y H:i'),
        ]);

        $this->send(Notice::BookingRemarksReport, ['data' => today()->format('d/m/Y'), 'lista' => new HtmlString(NoticeTable::html(['Embarque', 'Mensagem', 'Criado Por', 'Criado Em'], $rows, ''))]);

        return $remarks->count();
    }

    /** @return int reservas listadas */
    public function withoutPreAdvise(): int
    {
        if (! Notice::WithoutPreAdviseReport->enabled()) {
            return 0;
        }

        // a mesma lista da tela Exceções Pré-Alerta
        $bookings = app(PreAdviseExceptions::class)->pending()
            ->with(['cliente', 'portoOrigem', 'portoDestino', 'navio', 'goods.equipment'])
            ->orderBy('chegada_prevista')
            ->orderBy('embarque_id')
            ->get();

        $date = fn (?string $value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $rows = $bookings->map(fn (Embarque $booking) => [
            $booking->booking,
            $booking->house_bl,
            $booking->cliente?->nome,
            new HtmlString('<ul>'.$booking->goods->map(fn ($item) => '<li>'.e($item->quantidade.' X '.$item->equipment?->nome).'</li>')->implode('').'</ul>'),
            $booking->portoOrigem?->nome,
            $booking->portoDestino?->nome,
            $booking->navio?->nome,
            $date($booking->saida_efetiva),
            $date($booking->chegada_prevista),
        ]);

        $table = $bookings->isEmpty()
            ? '<p>Nenhum registro encontrado.</p>'
            : NoticeTable::html(['Booking', 'House BL', 'Exportador', 'Tipo de Equipamento', 'Porto de Embarque', 'Porto de Destino', 'Nome do Navio', 'Saída Efetiva', 'ETA'], $rows, 'border="1"');

        $this->send(Notice::WithoutPreAdviseReport, ['lista' => new HtmlString($table)]);

        return $bookings->count();
    }

    /** @param  array<string, mixed>  $values */
    private function send(Notice $notice, array $values): void
    {
        [$subject, $html] = app(RenderNoticeEmail::class)($notice, $values);

        app(SendNoticeMail::class)($subject, $html, $notice->recipients());
    }
}
