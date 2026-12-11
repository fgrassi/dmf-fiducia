<?php

namespace App\Actions\Reports;

use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\Embarque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use TCPDF;

/**
 * cron/mapaEmbarquesClientes (legado), "Mapa de Reservas": para cada cliente com importação marítima a caminho (ou já no porto e sujeita
 * a demurrage), um PDF com as reservas na água e as em terra, enviado aos contatos de importação do cliente. Fora a ACEX (4677). O
 * mesmo relatório, com contatos próprios, existe no legado para Artecola, Benoit e Medlive (mapaEmbarquesArtecola etc.): não portados,
 * esses clientes recebem o mapa geral.
 *
 * Diferenças do legado: a coluna "Saida Prevista" mostrava a saída efetiva sob o título errado e agora o título diz "Saída Efetiva";
 * reserva sem free time deixa o "Início do Demurrage" em branco (o legado imprimia 01/01/1970); cliente sem contato de importação
 * não recebe nada (o legado tentava enviar sem destinatário).
 */
class ClientShipmentMap
{
    private const EXCEPT_CLIENT = 4677;

    private const LCL = 20;

    private const GROUNDED_DAYS = 180;

    private const IMPORT_CONTACT_TYPE = 7;

    private const RED = [165, 29, 33];

    private const COLUMNS = ['Reserva', 'Invoice', 'Origem', 'Destino', 'Saída Efetiva', 'Chegada Prevista', 'Equipamentos', 'Free Time Demurrage', 'Início do Demurrage'];

    /** @return int clientes que receberam o mapa */
    public function __invoke(): int
    {
        if (! Notice::ClientShipmentMap->enabled()) {
            return 0;
        }

        $sent = 0;

        foreach ($this->clients() as $client) {
            $afloat = $this->afloat($client->pessoa_id);
            $grounded = $this->grounded($client->pessoa_id);
            $recipients = $this->recipients($client->pessoa_id);

            if (($afloat->isEmpty() && $grounded->isEmpty()) || $recipients->isEmpty()) {
                continue;
            }

            $path = tempnam(sys_get_temp_dir(), 'mapa').'.pdf';
            file_put_contents($path, $this->pdf($client->nome, $afloat, $grounded)->Output('', 'S'));

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ClientShipmentMap, ['cliente' => $client->nome, 'data' => today()->format('d/m/Y')]);
            app(SendNoticeMail::class)($subject, $html, $recipients->all(), from: 'importacao@dmflog.com.br', fromName: 'DMF Import Team', replyTo: 'importacao@dmflog.com.br', attachments: [$path => 'mapa_reserva.pdf']) && $sent++;

            @unlink($path);
        }

        return $sent;
    }

    /** @return Collection<int, object{pessoa_id: int, nome: string}> clientes com importação a caminho ou em terra com container ainda não devolvido */
    private function clients(): Collection
    {
        $base = fn () => DB::table('pessoa as p')
            ->join('embarque as e', 'e.cliente_id', '=', 'p.pessoa_id')
            ->join('mercadoria as m', 'm.embarque_id', '=', 'e.embarque_id')
            ->where('e.impor_expor', 'i')
            ->where('e.tipo_embarque', 'm')
            ->where('e.finalizado', '<>', 'c')
            ->where('m.tipo_container_id', '<>', self::LCL)
            ->where('e.cliente_id', '<>', self::EXCEPT_CLIENT)
            ->select('p.pessoa_id', 'p.nome');

        $onWater = $base()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('departure_confirmation as dc')->whereColumn('dc.ref_embarque', 'e.embarque_id'))
            ->where('e.chegada_prevista', '>', now()->toDateTimeString());
        $grounded = $base()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('arrival_confirmation as ac')->whereColumn('ac.ref_embarque', 'e.embarque_id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('fin_demurrage as fd')->whereColumn('fd.ref_embarque', 'e.embarque_id')->whereNull('fd.data_devolucao'));

        return $onWater->union($grounded)->get()->unique('pessoa_id')->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** @return Collection<int, Embarque> */
    private function afloat(int $client): Collection
    {
        return $this->bookings($client)->where('chegada_prevista', '>=', today()->toDateString())->orderBy('chegada_prevista')->orderBy('embarque_id')->get();
    }

    /** @return Collection<int, Embarque> as dos últimos 180 dias que ainda têm container sem devolução */
    private function grounded(int $client): Collection
    {
        return $this->bookings($client)
            ->whereBetween('chegada_prevista', [today()->subDays(self::GROUNDED_DAYS)->toDateString(), today()->toDateString()])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('fin_demurrage as fd')->whereColumn('fd.ref_embarque', 'embarque.embarque_id')->whereNull('fd.data_devolucao'))
            ->orderBy('chegada_efetiva')
            ->orderBy('embarque_id')
            ->get();
    }

    /** @return Builder<Embarque> */
    private function bookings(int $client): Builder
    {
        return Embarque::query()
            ->with(['portoOrigem', 'portoDestino', 'goods' => fn ($q) => $q->where('tipo_container_id', '<>', self::LCL), 'goods.equipment'])
            ->where('cliente_id', $client)
            ->where('impor_expor', 'i')
            ->where('tipo_embarque', 'm')
            ->where('finalizado', '<>', 'c')
            ->whereHas('goods', fn ($q) => $q->where('tipo_container_id', '<>', self::LCL));
    }

    /** @return Collection<int, string> */
    private function recipients(int $client): Collection
    {
        return DB::table('usuario as u')
            ->join('pessoa_usuario as pu', 'pu.usuario_id', '=', 'u.usuario_id')
            ->join('pessoa_usuario_tipo_usuario as putu', 'putu.pessoa_usuario_id', '=', 'pu.pessoa_usuario_id')
            ->where('pu.pessoa_id', $client)
            ->where('u.status', 1)
            ->where('u.receber_documentos', 's')
            ->where('putu.tipo_usuario_id', self::IMPORT_CONTACT_TYPE)
            ->orderBy('u.usuario_id')
            ->pluck('u.email')
            ->map(fn ($email) => trim((string) $email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();
    }

    /**
     * @param  Collection<int, Embarque>  $afloat
     * @param  Collection<int, Embarque>  $grounded
     */
    public function pdf(string $client, Collection $afloat, Collection $grounded): TCPDF
    {
        $pdf = new TCPDF('L', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics do Brasil');
        $pdf->SetTitle("DMF Logistics do Brasil - Relatorio de Reservas: {$client}");
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false);

        $this->page($pdf, $client);

        if ($afloat->isNotEmpty()) {
            $this->title($pdf, 'Relação de Embarques na água', 40);
            $this->head($pdf);
            $afloat->each(fn (Embarque $booking) => $this->row($pdf, $client, $booking, $booking->chegada_prevista));
        }

        $pdf->Ln(8);
        $this->title($pdf, 'Relação de Embarques em Terra (sujeitos a Demurrage)', null);
        $this->head($pdf);

        if ($grounded->isEmpty()) {
            $pdf->SetTextColor(...self::RED);
            $pdf->SetFont('Helvetica', 'B', 10);
            $pdf->MultiCell(150, 4, 'Nenhum registro encontrado', 0, 'L', false, 1, 10, '', true);
        }

        $grounded->each(fn (Embarque $booking) => $this->row($pdf, $client, $booking, $booking->chegada_efetiva ?: $booking->chegada_prevista));

        return $pdf;
    }

    private function page(TCPDF $pdf, string $client): void
    {
        $pdf->AddPage();
        $pdf->Image(resource_path('images/mapa_header.png'), 0, 0, 300, 32);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 18);
        $pdf->MultiCell(150, 5, 'MAPA DE RESERVAS', 0, 'L', false, 1, 10, 5);
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->MultiCell(200, 5, $client, 0, 'L', false, 1, 10, 15);
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->MultiCell(290, 5, 'Página '.$pdf->getPage(), 0, 'R', false, 1, 0, 5);
        $pdf->MultiCell(290, 5, today()->format('d/m/Y'), 0, 'R', false, 1, 0, 20);
        $pdf->SetY(40);
    }

    private function title(TCPDF $pdf, string $text, ?int $y): void
    {
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->MultiCell(200, 5, $text, 0, 'L', false, 1, 10, $y ?? '');
        $pdf->Ln(1);
    }

    private function head(TCPDF $pdf): void
    {
        $pdf->SetFillColor(...self::RED);
        $pdf->SetDrawColor(...self::RED);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 7);

        foreach (self::COLUMNS as $i => $column) {
            $pdf->MultiCell(30, 4, $column, 1, 'C', true, 0, $i === 0 ? 10 : '', '', true);
        }

        $pdf->Ln();
    }

    private function row(TCPDF $pdf, string $client, Embarque $booking, mixed $arrival): void
    {
        if ($pdf->GetY() >= 190) {
            $this->page($pdf, $client);
            $this->head($pdf);
        }

        $freeTime = filled($booking->free_time) ? (int) $booking->free_time : null;
        $start = $freeTime !== null && $booking->chegada_prevista ? Carbon::parse($booking->chegada_prevista)->addDays($freeTime) : null;
        $cells = [
            $booking->booking, $booking->invoice, $booking->portoOrigem?->nome, $booking->portoDestino?->nome,
            $this->date($booking->saida_efetiva), $this->date($arrival),
            $booking->goods->map(fn ($item) => $item->quantidade.'*'.$item->equipment?->nome)->implode(', '),
            $freeTime ?? '', $start?->format('d/m/Y') ?? '',
        ];

        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', '', 7);
        $height = 4 * max(array_map(fn ($cell) => $pdf->getNumLines((string) $cell, 30), $cells));

        foreach ($cells as $i => $cell) {
            $pdf->MultiCell(30, $height, (string) $cell, 1, 'C', false, 0, $i === 0 ? 10 : '', '', true);
        }

        $pdf->Ln();
    }

    private function date(mixed $value): string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }
}
