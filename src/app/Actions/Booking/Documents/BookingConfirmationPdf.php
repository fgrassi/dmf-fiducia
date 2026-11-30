<?php

namespace App\Actions\Booking\Documents;

use App\Actions\Booking\ExportQuotationReferences;
use App\Models\Embarque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TCPDF;

/**
 * booking/downloadPdf (legado, ConfirmacaoReservaDocs::geraPdf): "Confirmação de Reserva" ou "Alteração de Reserva" ao cliente, com
 * as posições fixas do legado (mm). Na exportação leva as despesas, os deadlines, os locais dos containers e as páginas das
 * condições (Configurações PDF do legado); na importação, os contatos para draft.
 *
 * Diferenças: o título sai em Helvetica negrito (o legado usa BebasNeue), o transit time fica em branco sem ETD (o legado contava a
 * partir de hoje) e a página das taxas entra depois da última mesmo quando as condições passam de uma página (o legado escrevia
 * uma por cima da outra). A versão sem valores não é gerada: no gerenciador a lista de clientes dela vinha vazia, ela só existe na API.
 */
class BookingConfirmationPdf
{
    public const CONFIRMATION = 'confirmacao';

    public const UPDATE = 'alteracao';

    public const TITLES = [
        self::CONFIRMATION => 'Booking Confirmation / Confirmação de Reserva',
        self::UPDATE => 'Booking Update / Alteração de Reserva',
    ];

    private const RED = [165, 29, 33];

    /** Altura útil da página; depois dela o bloco vai para a próxima. */
    private const MAX_Y = 284;

    /** País de destino (EUA) que, com fechamento na origem e sem BL direto, chama o número de NRA. */
    private const NRA_COUNTRY = 4;

    /** Formatação aceita nos textos de cadastro que o PDF interpreta como HTML. */
    private const MARKUP = ['p', 'br', 'b', 'i', 'u', 'strong', 'em', 'ul', 'ol', 'li'];

    private const BILLING = ['c' => 'CC', 'p' => 'PP', 'a' => 'PA', 'f' => 'PA', 's' => 'SEG'];

    /** Quem recebe documentos, por parte da reserva. */
    private const DOCUMENT_CONTACTS = [
        'embarque_contato_cliente' => 'Cliente',
        'embarque_contato_importador' => 'Consignee',
        'embarque_contato_notify' => 'Notify',
        'embarque_contato' => 'Shipper',
    ];

    public function __construct(private BillingInstruction $instruction, private ExportQuotationReferences $references) {}

    /** O legado não oferece a confirmação na exportação aérea nem na reserva cancelada. */
    public static function allows(Embarque $booking): bool
    {
        return in_array($booking->tipo_embarque, ['m', 'a'], true)
            && $booking->finalizado !== 'c'
            && ! ($booking->impor_expor === 'e' && $booking->tipo_embarque === 'a');
    }

    public function __invoke(Embarque $booking, string $kind): StreamedResponse
    {
        $pdf = $this->render($booking, $kind);

        return response()->streamDownload(
            fn () => print ($pdf->Output('', 'S')),
            str_replace(['/', '\\'], '-', (string) $booking->booking).'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function render(Embarque $booking, string $kind): TCPDF
    {
        $export = $booking->impor_expor === 'e';
        $carrier = $booking->armador_id ? DB::table('armador')->where('armador_id', $booking->armador_id)->first() : null;
        $pdf = $this->document((string) $booking->booking);

        $this->header($pdf, $booking, $kind, $export, $carrier);
        $this->goods($pdf, $booking);
        $this->freeTime($pdf, $booking, $export, $carrier);

        if (! $export) {
            $this->draftContacts($pdf, $booking);

            return $pdf;
        }

        $this->expenses($pdf, $booking);
        $this->deadlines($pdf, $booking);
        $this->containerLocations($pdf, $booking);
        $this->onlineBl($pdf, $booking);
        $this->notice($pdf, $booking);
        $this->conditions($pdf, $booking);

        return $pdf;
    }

    /** customPdf (legado): "Página x/y" no topo e no rodapé, com a reserva. */
    private function document(string $booking): TCPDF
    {
        $pdf = new class('P', 'mm', 'A4', true) extends TCPDF
        {
            public string $booking = '';

            public function Header(): void
            {
                $this->SetFont('helvetica', 'B', 8);
                $this->Cell(0, 10, 'Página '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, false, 'R', false, '', 0, false, 'T', 'M');
            }

            public function Footer(): void
            {
                $this->SetFont('helvetica', 'B', 8);
                $this->Cell(70, 10, 'Booking / Reserva: '.$this->booking, 0, false, 'L', false, '', 0, false, 'T', 'M');
                $this->Cell(50, 10, '© '.now()->year.' DMF Logistics do Brasil LTDA (www.dmflog.com.br)', 0, false, 'C');
                $this->Cell(0, 10, 'Página '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, false, 'R', false, '', 0, false, 'T', 'M');
            }
        };

        $pdf->booking = $booking;
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetFooterMargin(10);
        $pdf->setImageScale(4);
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(true, 7);
        $pdf->SetDrawColor(...self::RED);

        return $pdf;
    }

    private function header(TCPDF $pdf, Embarque $booking, string $kind, bool $export, ?object $carrier): void
    {
        $requested = $kind === self::UPDATE ? today()->toDateString() : $booking->data_topo;

        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(90, 5, 'Data: '.$this->date($requested), 0, 'L', false, 1, 10, 3, true);
        $pdf->SetMargins(10, 10, 10);
        $pdf->Image(resource_path('images/logo_head_1.png'), 37, 3, 40);
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->SetTextColor(...self::RED);
        $pdf->MultiCell(135, 5, self::TITLES[$kind] ?? self::TITLES[self::CONFIRMATION], 0, 'L', false, 1, 70, 12, true);
        $pdf->SetFont('Helvetica', 'BI', 8);
        $pdf->MultiCell(190, 5, 'According to your information, we confirm your booking / Conforme suas informações, confirmamos sua reserva de praça:', 0, 'C', false, 1, 10, 25);

        if ($this->flagsDangerousCargo($booking)) {
            $pdf->SetFont('Helvetica', 'BU', 16);
            $pdf->MultiCell(190, 8, 'CARGA PERIGOSA', 0, 'R', false, 1, 10, 29, true);
        }

        $nra = $export && $booking->tipo_fechamento === 'o' && (int) $booking->bl_direto === 0
            && (int) DB::table('porto')->where('porto_id', $booking->porto_destino_id)->value('ref_pais') === self::NRA_COUNTRY;

        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->MultiCell(190, 5, ($nra ? 'NRA/' : '').'BOOKING NUMBER: '.$booking->booking, 0, 'R', false, 1, 10, 35);

        $pdf->SetFont('Helvetica', '', 7);

        // Rótulos: [largura, texto, borda, x, y].
        foreach ([
            [190, 'Shipper / Exportador', 'T', 10, 42],
            [190, 'Contact / Contato', 'T', 10, 50],
            [75, 'Commercial Invoice / Fatura Comercial', 'TR', 10, 58],
            [40, 'Incoterm / Incoterm do Embarque', 'TR', 85, 58],
            [75, 'DMF Reference / Referência DMF', 'T', 125, 58],
            [190, 'Consignee / Importador', 'T', 10, 66],
            [75, 'Vessel / Navio', 'TR', 10, 74],
            [40, 'Vg.', 'TR', 85, 74],
            [75, 'SS Line / Armador', 'T', 125, 74],
            [190, 'Place of Receipt / Local de Recebimento', 'T', 10, 82],
            [95, 'Origin / Origem', 'TR', 10, 90],
            [95, 'Destination / Destino', 'T', 105, 90],
            [190, 'Place of Delivery / Local de Entrega', 'T', 10, 98],
            [95, $export ? 'Port of Transhipment / Transbordo' : 'Via', 'TR', 10, 106],
            [95, 'Estimated Transit Time / Transit Time Estimado*', 'T', 105, 106],
            [95, 'Estimated Departure / Saida Prevista', 'TR', 10, 114],
            [95, 'Estimated Arrival / Chegada Prevista', 'T', 105, 114],
        ] as [$width, $label, $border, $x, $y]) {
            $pdf->MultiCell($width, 8, $label, $border, 'L', false, 1, $x, $y, true);
        }

        $name = fn (string $table, string $key, mixed $id) => $id ? (string) DB::table($table)->where($key, $id)->value('nome') : '';
        $contacts = DB::table('embarque_contato as c')->join('usuario as u', 'u.usuario_id', '=', 'c.usuario_id')
            ->where('c.embarque_id', $booking->getKey())->where('u.status', 1)->orderBy('u.nome')->pluck('u.nome')->implode(', ');
        $reference = $export
            ? (($this->references)([$booking->cotacao_expo_id])[$booking->cotacao_expo_id] ?? '')
            : (string) DB::table('cotacao_impo')->where('cotacao_impo_id', $booking->cotacao_impo_id)->value('referencia');

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);

        // Valores: [largura, texto, x, y].
        foreach ([
            [190, $name('pessoa', 'pessoa_id', $booking->pessoa_id_cliente), 15, 46],
            [190, $contacts, 15, 54],
            [75, (string) $booking->invoice, 15, 62],
            [40, $booking->incotermName(), 90, 62],
            [75, $reference, 130, 62],
            [190, $name('pessoa', 'pessoa_id', $booking->pessoa_id_importador), 15, 70],
            [75, $name('navio', 'navio_id', $booking->navio_id), 15, 78],
            [40, (string) $booking->vg, 90, 78],
            [75, (string) ($carrier->nome ?? ''), 130, 78],
            [190, (string) $booking->place_of_receipt, 15, 86],
            [95, $this->instruction->port($booking->porto_origem_id), 15, 94],
            [95, $this->instruction->port($booking->porto_destino_id), 110, 94],
            [190, $this->instruction->delivery($booking), 15, 102],
            [95, (string) $booking->via, 15, 110],
            [95, $this->transit($booking), 110, 110],
            [95, $this->date($booking->saida_prevista), 15, 118],
            [95, $this->date($booking->chegada_prevista), 110, 118],
        ] as [$width, $value, $x, $y]) {
            $pdf->MultiCell($width, 8, $value, 0, 'L', false, 1, $x, $y, true);
        }
    }

    /** O aviso "CARGA PERIGOSA" pede mercadoria química e marcada como perigosa. */
    public function flagsDangerousCargo(Embarque $booking): bool
    {
        return $booking->hasChemicalGoods() && $booking->hasDangerousGoods();
    }

    private function goods(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFillColor(245, 245, 245);

        foreach ([[95, 'Merchandise / Mercadoria', 'T', 10], [47.5, 'Qty / Qtd', 'LT', 105], [27.5, 'Equip.', 'LT', 152.5], [20, 'Super Tested', 'LT', 180]] as [$width, $label, $border, $x]) {
            $pdf->MultiCell($width, 4.5, $label, $border, 'L', true, 1, $x, 122, true);
        }

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);
        $y = 122;

        $goods = DB::table('mercadoria as m')->leftJoin('tipo_container as t', 't.tipo_container_id', '=', 'm.tipo_container_id')
            ->where('m.embarque_id', $booking->getKey())->orderBy('m.nome')
            ->get(['m.nome', 'm.quantidade', 'm.super_testado', 't.nome as equipment']);

        foreach ($goods as $good) {
            $y += 4.5;
            $pdf->MultiCell(95, 4.5, (string) $good->nome, 'RT', 'L', false, 1, 10, $y, true);
            $pdf->MultiCell(47.5, 4.5, (string) $good->quantidade, 'RT', 'C', false, 1, 105, $y, true);
            $pdf->MultiCell(27.5, 4.5, (string) $good->equipment, 'RT', 'C', false, 1, 152.5, $y, true);
            $pdf->MultiCell(20, 4.5, $good->super_testado ? 'YES' : 'NO', 'T', 'C', false, 1, 180, $y, true);
        }

        $pdf->MultiCell(190, 4.5, '', 'B', 'C', false, 1, 10, $y, true);
    }

    /** Free time na origem, com a observação do armador (HTML do cadastro); na exportação, também o do destino. */
    private function freeTime(TCPDF $pdf, Embarque $booking, bool $export, ?object $carrier): void
    {
        $days = fn (mixed $value) => filled($value) ? "{$value} days" : '';
        $note = (string) ($carrier->obs_free_time ?? '');

        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetTextColor(...self::RED);
        $y = $pdf->GetY();
        $height = $note !== '' ? ceil($pdf->getStringHeight(145, $note)) : 3.5;
        $block = ceil(3.5 + $height + 1);
        $pdf->MultiCell(45, $block, 'Free Time Detention Origem / Origin', 'RB', 'L', false, 1, 10, $y, true);
        $pdf->MultiCell(145, $block, 'Obs. Free Time Origem / Origin', 'B', 'L', false, 1, 55, $y, true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(45, $height, $days($booking->free_time_detention), 0, 'L', false, 1, 15, $y + 4, true);
        $pdf->MultiCell(145, $height, $this->safeMarkup($note), 0, 'L', false, 1, 55, $y + 4, true, 0, true);

        if ($export && ($booking->free_time || filled($booking->obs_free_time_destino))) {
            $note = (string) $booking->obs_free_time_destino;

            $pdf->SetFont('Helvetica', '', 7);
            $pdf->SetTextColor(...self::RED);
            $pdf->Ln(1);
            $y = $pdf->GetY();
            $height = $note !== '' ? ceil($pdf->getStringHeight(145, $note)) : 7;
            $block = ceil(7 + $height + 1);
            $pdf->MultiCell(45, $block, 'Free Time Destino / Destination. Only for equipment usage (calendar days)', 'R', 'L', false, 1, 10, $y, true);
            $pdf->MultiCell(145, $block, 'Obs. Free Time Destino / Destination', 0, 'L', false, 1, 55, $y, true);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->MultiCell(45, $height, $days($booking->free_time), 0, 'L', false, 1, 15, $y + 7, true);
            $pdf->MultiCell(145, $height, $note, 0, 'L', false, 1, 55, $y + 7, true);
        }

        $pdf->Ln(1);
    }

    /** As despesas que o cliente vê (sem as escondidas do documento, ctrl3). */
    private function expenses(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetFillColor(245, 245, 245);
        $pdf->MultiCell(95, 4.5, 'Expenses / Despesas', 'TB', 'C', true, 0, 10, $pdf->GetY(), true);
        $pdf->MultiCell(47.5, 4.5, 'Value / Valor', 'TBL', 'C', true, 0, 105, '', true);
        $pdf->MultiCell(47.5, 4.5, 'Paid At', 'LTB', 'C', true, 0, 152.5, '', true);
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);

        foreach ($this->visibleExpenses($booking) as $expense) {
            $value = match (true) {
                (string) $expense->agreement === '1' => 'AS PER AGREEMENT',
                ! (float) $expense->selling_rate && (float) $expense->selling_rate_perc != 0 => number_format((float) $expense->selling_rate_perc, 2, ',', '.').' %',
                default => "{$expense->sr_symbol} ".number_format((float) $expense->selling_rate, 2, ',', '.'),
            };

            $pdf->MultiCell(95, 4.5, "{$expense->name} / {$expense->acronym}".(filled($expense->equipment) ? " ({$expense->equipment})" : ''), 'RB', 'L', false, 0, '', '', true);
            $pdf->MultiCell(47.5, 4.5, $value, 'RB', 'R', false, 0, '', '', true);
            $pdf->MultiCell(47.5, 4.5, self::BILLING[$expense->billing] ?? '', 'B', 'C', false, 0, '', '', true);
            $pdf->Ln();
        }
    }

    /** @return Collection<int, object> */
    public function visibleExpenses(Embarque $booking): Collection
    {
        return $this->instruction->expenseRows($booking)->reject(fn (object $expense) => (string) $expense->ctrl3 === '1')->values();
    }

    private function deadlines(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetFillColor(245, 245, 245);
        $pdf->MultiCell(190, 4.5, 'Cut Off / Deadlines', 'TB', 'C', true, 0, 10, '', true);
        $pdf->Ln();

        foreach ($this->deadlineLines($booking) as $label => $value) {
            $last = $label === 'Cut Off IMO / Dead line IMO';
            $pdf->SetTextColor(...self::RED);
            $pdf->SetFont('Helvetica', 'BI', 7);
            $pdf->Cell(95, 4.5, $label, $last ? 'TRB' : 'TR', 0, 'L');
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Helvetica', '', 7);
            $pdf->Cell(95, 4.5, $value, $last ? 'TB' : 'T', 1, 'R');
        }

        $pdf->Ln(2);
    }

    /** @return array<string, string> rótulo => data com hora (quando há) e o texto livre */
    public function deadlineLines(Embarque $booking): array
    {
        $moment = function (?string $value): string {
            if (blank($value) || str_starts_with($value, '0000')) {
                return '';
            }

            $date = Carbon::parse($value);

            return $date->format('d/m/Y').' AS '.$date->format('H:i:s').' HS';
        };
        $line = fn (string ...$parts) => trim(implode(' ', array_filter($parts, fn (string $part) => $part !== ''))).' (SUBJECT TO CHANGE)';

        return [
            'Cut Off / Dead line Draft' => $line($moment($booking->dead_line_draft_armador), (string) $booking->dead_line_draft),
            'Cut Off / Dead line VGM' => $line($moment($booking->dead_line_vgm)),
            'Cut Off Customs / Dead line Carga / Liberação' => $line($moment($booking->dead_line_carga_time), (string) $booking->dead_line_carga),
            'Cut Off IMO / Dead line IMO' => $line($booking->imoDeadlineText()),
        ];
    }

    private function containerLocations(TCPDF $pdf, Embarque $booking): void
    {
        $pickup = (string) $booking->local_retirada;
        $delivery = (string) $booking->local_entrega;
        $lines = max(
            $pickup !== '' ? $pdf->getNumLines(mb_strtoupper($pickup), 95) : 0,
            $delivery !== '' ? $pdf->getNumLines(mb_strtoupper($delivery), 95) : 0,
        );
        $height = $lines ? $lines * 2.8 : 8;
        $block = $lines ? $height + 8 : 8;

        if (ceil($pdf->GetY()) + $height > self::MAX_Y) {
            $pdf->AddPage();
        }

        $top = ceil($pdf->GetY());
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', 'BI', 8);
        $pdf->MultiCell(95, $block, 'Empty CNT Pick Up Location / Local de Retirada dos Containers', 'TB', 'L', false, 0, 10, $top, true);
        $pdf->MultiCell(95, $block, 'Container Terminal of Delivery / Local de Entrega dos Containers:', 'TLB', 'L', false, 0, 105, $top, true);
        $pdf->Ln(4);
        $y = $pdf->GetY();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(95, $height, $pickup, 0, 'L', false, 1, 10, $y, true);
        $pdf->MultiCell(95, $height, $delivery, 0, 'L', false, 1, 105, $y, true);
        $pdf->SetY($top + $block);
    }

    /** O link do BL online é o último que a reserva recebeu. */
    private function onlineBl(TCPDF $pdf, Embarque $booking): void
    {
        $url = (string) DB::table('bl_online_tokens')->where('booking_id', $booking->getKey())->orderByDesc('created_at')->orderByDesc('id')->value('url');

        if (! preg_match('#^https?://#i', $url)) {
            return;
        }

        $pdf->Ln(2);
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFont('Helvetica', 'BI', 8);
        $pdf->MultiCell(190, 5, 'BL Online:', 'T', 'L', false, 1, '', $pdf->GetY(), true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->writeHTMLCell(190, 5, 10, $pdf->GetY(), '<a href="'.e($url).'" style="font-size:8pt;">Acessar BL Online</a>', 'B', 1);
    }

    /** Avisos fixos e o comentário da reserva, que abre uma página quando não cabe. */
    private function notice(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(1);
        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->MultiCell(190, 5, '* NOTE QUE A DMF NÃO AUTORIZA A RETIRADA DE CONTAINER DESTE BOOKING PARA UTILIZAÇÃO EM OUTROS EMBARQUES', 0, 'L', false, 0, '', $pdf->GetY(), true);
        $pdf->Ln(3);
        $pdf->MultiCell(190, 5, '* Estimated Transit Time is subject to changes without prior notice by SS Line / Transit Time Estimado sujeito a alteração sem prévio aviso por parte do Armador', 0, 'L', false, 0, '', '', true);

        $comments = (string) $booking->comentarios;
        $height = ceil($pdf->getStringHeight(190, $comments));
        $extraPage = $pdf->GetY() + $height + 10 > self::MAX_Y;
        $extraPage && $pdf->AddPage();

        $pdf->Ln(6);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->MultiCell(190, 5, '* Gentileza notar que o draft deverá ser preenchido de acordo e enviado para o email: draft@dmflog.com.br', 0, 'L', false, 0, '', '', true);
        $pdf->Ln(3);
        $pdf->MultiCell(190, 5, '* Drafts enviados  para outro e-mail  não serão considerados.', 0, 'L', false, 0, '', '', true);

        if ($comments !== '') {
            $pdf->Ln(4);
            $pdf->SetTextColor(...self::RED);
            $pdf->SetFont('Helvetica', 'BI', 8);
            $y = $pdf->GetY();
            $pdf->MultiCell(190, $height + 4, 'Notice / Observação:', 'TB', 'L', false, 1, '', $y, true);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Helvetica', '', 7);
            $pdf->MultiCell(190, $height, $comments, 0, 'L', false, 1, 10, $y + 4, true);
        }

        $page = $extraPage ? '3/3' : '2/2';
        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->SetAutoPageBreak(false);
        $pdf->MultiCell(190, 5, "OBSERVAR NA PÁGINA {$page} INFORMAÇÕES IMPORTANTES QUE REGERÃO ESTE EMBARQUE", 0, 'C', false, 0, 10, 286, true);
        $pdf->SetAutoPageBreak(true, 7);
    }

    /** As condições do cadastro "Configurações PDF" do legado e a página das taxas de atraso. */
    private function conditions(TCPDF $pdf, Embarque $booking): void
    {
        $this->conditionsPage($pdf, 6);
        $pdf->writeHTMLCell(190, 4, '', '', nl2br($this->safeMarkup((string) DB::table('config_pdf')->where('config_pdf_id', 1)->value('observacao'))), 1);

        // As condições podem ter virado a página: o cursor volta para a primeira delas, e a próxima sobrescreveria a sobra.
        $pdf->lastPage();
        $this->conditionsPage($pdf, 6.3);
        // Agente que usa o próprio BL dispensa o texto das NRAs.
        $ownBl = (bool) DB::table('pessoa')->where('pessoa_id', $booking->pessoa_id_representante)->value('usar_bl_agente');
        $pdf->MultiCell(190, 4, ($ownBl ? '' : self::NRA_TERMS."\n\n").self::LATE_FEES, 1, 'L', false, 1);
    }

    /**
     * O TCPDF busca o que estiver em src e href (arquivo do servidor ou endereço interno), então só passam as tags de formatação,
     * sem nenhum atributo; o resto vira texto.
     */
    public function safeMarkup(string $html): string
    {
        $allowed = implode('|', self::MARKUP);
        $text = htmlspecialchars(strip_tags($html, self::MARKUP), ENT_NOQUOTES, 'UTF-8', false);

        return preg_replace("#&lt;(/?)({$allowed})(?![a-z0-9])(?:(?!&gt;|&lt;).)*?(/?)&gt;#is", '<$1$2$3>', $text);
    }

    private function conditionsPage(TCPDF $pdf, float $fontSize): void
    {
        $pdf->AddPage();
        $pdf->Ln(2);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', 'BI', 8);
        $pdf->Cell(190, 4, 'AS INFORMAÇÕES CONSTANTES ABAIXO REGERÃO ESTE EMBARQUE', 1, 1, 'C');
        $pdf->SetFont('Helvetica', 'I', $fontSize);
    }

    private function draftContacts(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetTextColor(...self::RED);
        $pdf->SetFillColor(245, 245, 245);
        $pdf->MultiCell(190, 5, 'Contatos para Draft', 'TB', 'C', true, 1, 10, $pdf->GetY());
        $y = $pdf->GetY();
        $pdf->MultiCell(60, 5, 'Empresa', 'TRB', 'C', true, 1, 10, $y, true);
        $pdf->MultiCell(70, 5, 'Nome', 'TRB', 'C', true, 1, 70, $y, true);
        $pdf->MultiCell(60, 5, 'E-mail', 'TB', 'C', true, 1, 140, $y, true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);

        foreach ($this->draftRecipients($booking) as [$company, $name, $email]) {
            // Diferença do legado: a lista continua na página seguinte em vez de sair da folha.
            if ($y + 10 > self::MAX_Y) {
                $pdf->AddPage();
                $y = 15;
            } else {
                $y += 5;
            }

            $pdf->MultiCell(60, 5, $company, 'RB', 'L', false, 1, 10, $y, true);
            $pdf->MultiCell(70, 5, $name, 'RB', 'L', false, 1, 70, $y, true);
            $pdf->MultiCell(60, 5, $email, 'B', 'L', false, 1, 140, $y, true);
        }
    }

    /**
     * getContatosDraft e getContatosDocs (legado): os contatos de trading, assessoria e despachante marcados para draft do cliente,
     * e os contatos da reserva que recebem documentos (no lugar da empresa, a parte).
     *
     * @return list<array{0: string, 1: string, 2: string}> [empresa, nome, e-mail]
     */
    public function draftRecipients(Embarque $booking): array
    {
        $rows = [];

        foreach ([
            // [parte na reserva, contatos, chave do contato, coluna da parte no contato, nome, e-mail, vínculo com o cliente]
            [$booking->trading_id, 'trading_contato', 'trading_contato_id', 'trading_id', 'nome', 'email', 'pessoa_contato_trading', 'trading'],
            [$booking->assessoria_id, 'assessoria_contato', 'assessoria_contato_id', 'assessoria_id', 'nome', 'email', 'pessoa_contato_assessoria', 'assessoria'],
            [$booking->despachante_id, 'despachante_contato', 'id', 'ref_despachante', 'name', 'email', 'pessoa_contato_despachante', 'despachante'],
        ] as [$id, $table, $key, $column, $name, $email, $link, $company]) {
            if (! $id) {
                continue;
            }

            $companyName = (string) DB::table($company)->where("{$company}_id", $id)->value('nome');

            foreach (DB::table("{$table} as c")
                ->join("{$link} as p", "p.{$company}_contato_id", '=', "c.{$key}")
                ->where("c.{$column}", $id)
                ->where('p.pessoa_id', $booking->cliente_id)
                ->where('p.draft', 1)
                ->where('c.status', 1)
                ->orderBy("c.{$key}")
                ->get(["c.{$name} as name", "c.{$email} as email"]) as $contact) {
                $rows[] = [$companyName, (string) $contact->name, (string) $contact->email];
            }
        }

        foreach (self::DOCUMENT_CONTACTS as $table => $party) {
            foreach (DB::table("{$table} as c")->join('usuario as u', 'u.usuario_id', '=', 'c.usuario_id')
                ->where('c.embarque_id', $booking->getKey())->where('u.receber_documentos', 's')->where('u.status', 1)
                ->orderBy('c.embarque_contato_id')->get(['u.nome', 'u.email']) as $user) {
                $rows[] = [$party, (string) $user->nome, (string) $user->email];
            }
        }

        return $rows;
    }

    /** Dias entre a saída e a chegada previstas. */
    private function transit(Embarque $booking): string
    {
        if ($this->date($booking->saida_prevista) === '' || $this->date($booking->chegada_prevista) === '') {
            return '';
        }

        $days = (int) abs(Carbon::parse($booking->saida_prevista)->startOfDay()->diffInDays(Carbon::parse($booking->chegada_prevista)->startOfDay()));

        return $days.($days === 1 ? ' DAY / DIA' : ' DAYS / DIAS');
    }

    private function date(?string $value): string
    {
        return blank($value) || str_starts_with($value, '0000') ? '' : Carbon::parse($value)->format('d/m/Y');
    }

    private const NRA_TERMS = 'U.S. TRADES: DMF Logistics do Brasil has opted to be exempt from U.S. tariff publication requirements per 46 C.F.R. §520 and 532. In that respect DMF Logistics do Brasil has opted for exclusive use of Negotiated Rate Arrangements (“NRAs”) effective August 22, 2018. THE SHIPPER’S BOOKING OF CARGO AFTER RECEIVING THE TERMS OF THIS NRA OR NRA AMENDMENT CONSTITUTES ACCEPTANCE OF THE RATES AND TERMS OF THIS NRA OR NRA AMENDMENT.
See DMF Logistics do Brasil FMC Rules Tariff: http://www.dmflog.com';

    private const LATE_FEES = 'NOTAR ABAIXO OS VALORES REFERENTE A TAXA A SER APLICADA PARA ATRASO NOS PAGAMENTOS DE IMPORTAÇÃO / EXPORTAÇÃO:

ZIM Lines:

Informamos que o cálculo referente a multa sobre atraso nos pagamentos sofrerá alteração, conforme descrito abaixo:
Delay Fee – O não pagamento em até 05 dias corridos, contados da data de emissão da nota de débito, implicará em multa de 2% a partir do 1º dia seguinte ao vencimento. A multa sofrerá acréscimo de 1% a cada 10 novos dias de atraso, limitado ao percentual máximo de 10%.

O atraso no pagamento também implicará em juros de 1% ao mês, limitados a 12% ao ano, além de honorários advocatícios, custas e despesas processuais em caso de interposição de medida judicial.

* Taxa também é aplicada para débitos relativos à Demurrage e Detention.';
}
