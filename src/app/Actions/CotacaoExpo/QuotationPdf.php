<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\Porto;
use Illuminate\Support\Facades\DB;
use TCPDF;

/**
 * cotacaoExpo/pdf (a proposta) e cotacaoExpo/imprimir (o espelho, com compra e venda de cada despesa) do legado, nas mesmas
 * posições, com o logo e o rodapé de CotacaoExpoPdf em todas as páginas. Os valores da proposta vêm de QuotationPdfData.
 *
 * Diferenças: os títulos saem em Helvetica negrito (o legado usa BebasNeue) e, por correção, as linhas de despesa e as
 * observações que não cabem na página passam para uma página nova (o legado as cortava no rodapé).
 */
class QuotationPdf
{
    public const MSC = 13;

    private const RED = [165, 29, 33];

    private const BLACK = [0, 0, 0];

    private const GRAY = [209, 211, 212];

    private const LINE = 4;

    /** Onde começa o rodapé. */
    private const FOOTER_Y = 280;

    private const DISCLAIMER = 'THE SHIPPER’S BOOKING OF CARGO AFTER RECEIVING THE TERMS OF THIS NRA OR NRA AMENDMENT CONSTITUTES ACCEPTANCE OF THE RATES AND TERMS OF THIS NRA OR NRA AMENDMENT';

    private const BILLING = ['c' => 'CC', 'p' => 'PP', 'a' => 'PA', 's' => 'SEG'];

    private const PROPOSAL = 'PROPOSTA DE TRANSPORTE INTERNACIONAL';

    private const MIRROR = 'ESPELHO PROPOSTA DE TRANSPORTE INTERNACIONAL';

    private CotacaoExpo $quotation;

    /** O topo das páginas novas: título, altura dele e se leva o título em inglês (nulo: sem ele e sem o aviso do NRA). */
    private string $title;

    private float $titleY;

    private ?bool $subtitle;

    public function __construct(private QuotationPdfData $values) {}

    public function render(CotacaoExpo $quotation): TCPDF
    {
        $this->start($quotation, self::PROPOSAL, 18, true);
        $data = ($this->values)($quotation);
        $pdf = $this->document('DMF Logistics - Cotação', 'Documento de Cotação');

        $this->page($pdf);
        $this->identification($pdf, $quotation, $data['factor']);
        $pdf->Ln();
        $pdf->Ln(4);
        $pdf->SetDrawColor(...self::RED);
        $pdf->SetFillColor(...self::GRAY);

        $data['lcl'] ? $this->lclExpenses($pdf, $data) : $this->fullExpenses($pdf, $data);

        $this->color($pdf, self::RED);
        $pdf->Ln(2);
        $this->notes($pdf, 'Observações / Notes');

        $this->start($quotation, self::PROPOSAL, 20, false);
        $this->page($pdf);
        $pdf->Ln(20);
        $this->remarks($pdf, (int) $quotation->armador_id === self::MSC);

        return $pdf;
    }

    /** imprimir (legado): os dados da cotação e cada despesa gravada, por equipamento e nome, com compra, venda e cobrança. */
    public function mirror(CotacaoExpo $quotation): TCPDF
    {
        $this->start($quotation, self::MIRROR, 20, null);
        $pdf = $this->document('DMF Logistics - Cobrança', 'Documento de Cobrança ');

        $this->page($pdf);

        foreach ([
            [95, $quotation->cliente?->nome, 15, 37], [47.5, $quotation->referencia, 110, 37], [47.5, $quotation->created_at?->format('d/m/Y'), 157.5, 37],
            [95, $this->port($quotation->portoOrigem), 15, 47], [47.5, $quotation->mostra_armador ? $quotation->armador?->nome : '', 110, 47],
            [95, $this->port($quotation->portoDestino), 15, 57], [47.5, $quotation->frequencia, 110, 57],
            [190, $this->finalDestination($quotation), 15, 67],
            [95, $quotation->transbordo, 15, 77], [47.5, $quotation->transit_time, 77.5, 77],
            [47.5, $quotation->effective_date?->format('d/m/Y'), 140, 77], [0, $quotation->validade?->format('d/m/Y'), 175, 77],
            [185, $quotation->produto?->nome, 15, 87],
        ] as [$width, $text, $x, $y]) {
            $pdf->MultiCell($width, 5, (string) $text, 0, 'L', false, 0, $x, $y, false);
        }

        $pdf->SetDrawColor(...self::RED);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, '', 'B', 'L', false, 1, 10, 30, true);

        foreach ([
            [95, 'Cliente', 'BR', 10, 35], [47.5, 'Referência', 'BR', 105, 35], [47.5, 'Data', 'B', 152.5, 35],
            [95, 'Porto de Embarque', 'BR', 10, 45], [95, 'Armador', 'B', 105, 45],
            [95, 'Porto de Destino', 'BR', 10, 55], [95, 'Frequência do Navio', 'B', 105, 55],
            [190, 'Place of Delivery / Local de Entrega', 'B', 10, 65],
            [62.5, 'Rota / Via', 'BR', 10, 75], [62.5, 'Tempo de Transito Estimado (dias)', 'BR', 72.5, 75],
            [65, 'Effective Date', 'B', 135, 75], [0, 'Validade', 'L', 170, 75],
            [190, 'Produto', 'B', 10, 85],
        ] as [$width, $label, $border, $x, $y]) {
            $pdf->MultiCell($width, 10, $label, $border, 'L', false, 1, $x, $y, true);
        }

        $pdf->SetFillColor(...self::GRAY);
        $pdf->Ln(5);
        $header = function () use ($pdf) {
            foreach ([[45, 'Despesa', 10], [45, 'Equipamento', ''], [30, 'Compra', ''], [30, 'Venda', ''], [30, 'Tipo', '']] as [$width, $title, $x]) {
                $pdf->MultiCell($width, 5, $title, 0, 'C', true, 0, $x, '', true);
            }
            $pdf->Ln(5);
        };
        $header();

        $items = $quotation->items()
            ->with(['expense.unity', 'equipment', 'purchaseCurrency', 'saleCurrency'])
            ->join('fin_expenses as f', 'f.id', '=', 'cotacao_expo_item.despesa_id')
            ->orderBy('cotacao_expo_item.tipo_container_id')
            ->orderBy('f.name')
            ->select('cotacao_expo_item.*')
            ->get();

        foreach ($items as $item) {
            if ($this->makeRoom($pdf, 5)) {
                $this->color($pdf, self::RED);
                $header();
            }

            $this->color($pdf, self::BLACK);
            $pdf->MultiCell(45, 5, (string) $item->expense?->label, 1, 'C', false, 0, 10, '', true);
            $pdf->MultiCell(45, 5, (string) $item->equipment?->nome, 1, 'C', false, 0, '', '', true);
            $pdf->MultiCell(30, 5, $item->purchaseCurrency?->symbol.QuotationPdfData::number((float) $item->valor_compra), 1, 'C', false, 0, '', '', true);
            $pdf->MultiCell(30, 5, $item->all_in ? 'INCLUSO' : $item->saleCurrency?->symbol.QuotationPdfData::number((float) $item->valor_venda), 1, 'C', false, 0, '', '', true);
            $pdf->MultiCell(30, 5, self::BILLING[$item->tipo_cobranca] ?? '', 1, 'C', false, 0, '', '', true);
            $pdf->Ln();
        }

        $this->color($pdf, self::RED);
        $this->notes($pdf, 'Observações');

        return $pdf;
    }

    private function start(CotacaoExpo $quotation, string $title, float $titleY, ?bool $subtitle): void
    {
        $quotation->loadMissing(['cliente', 'armador', 'portoOrigem', 'portoDestino', 'produto']);
        $this->quotation = $quotation;
        $this->title = $title;
        $this->titleY = $titleY;
        $this->subtitle = $subtitle;
    }

    private function document(string $title, string $subject): TCPDF
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle($title);
        $pdf->SetSubject($subject);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        return $pdf;
    }

    /** Uma página com o logo e o rodapé de CotacaoExpoPdf, o título, a referência e o número da página. */
    private function page(TCPDF $pdf): void
    {
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->Image(resource_path('images/logo_head.png'), 18, 10, 45, 18);
        $this->footer($pdf);

        $this->color($pdf, self::RED);
        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->MultiCell(140, 5, $this->title, 0, 'C', false, 1, 60, $this->titleY);

        if ($this->subtitle) {
            $pdf->SetFont('Helvetica', 'B', 8);
            $pdf->MultiCell(140, 5, 'QUOTATION FOR INTERNATIONAL TRANSPORT', 0, 'C', false, 1, 60, 24);
        }

        if ($this->subtitle !== null) {
            $pdf->SetFont('Helvetica', '', 6);
            $pdf->MultiCell(120, 5, self::DISCLAIMER, 0, 'C', false, 1, 44, $this->subtitle ? 29 : 26);
        }

        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(190, 5, $this->quotation->referencia, 0, 'R', false, 1, 10, 10);
        $pdf->MultiCell(0, 0, 'Página '.$pdf->getAliasNumPage().'/'.$pdf->getAliasNbPages(), 0, 'L', false, 1, 10, 10);
        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::BLACK);
    }

    /** CotacaoExpoPdf::Footer: a faixa cinza com o endereço, os telefones e o site. */
    private function footer(TCPDF $pdf): void
    {
        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::RED);
        $pdf->SetFillColor(209, 209, 209);
        $pdf->Rect(0, self::FOOTER_Y, 210, 14, 'F');

        foreach ([
            282 => 'Rua Borges de Medeiros, 274 - Santa Cruz do Sul - RS - Brasil - CEP 96810-034',
            285 => 'PABX +55 (51) 3717-8200 - FAX +55 (51) 3717-8224 ',
            288 => 'www.dmflog.com.br - dmf@dmflog.com.br ',
        ] as $y => $text) {
            $pdf->MultiCell(210, 0, $text, 0, 'C', false, 1, 0, $y, true);
        }
    }

    /** Os quadros de dados da proposta: cada linha cresce com o texto, como no legado. */
    private function identification(TCPDF $pdf, CotacaoExpo $quotation, ?float $factor): void
    {
        $receipt = (string) $quotation->place_of_receipt;
        $carrier = $quotation->mostra_armador ? (string) $quotation->armador?->nome : '';
        $origin = $this->port($quotation->portoOrigem);
        $destination = $this->port($quotation->portoDestino);
        $frequency = (string) $quotation->frequencia;
        $delivery = $this->finalDestination($quotation);
        $transshipment = (string) $quotation->transbordo;
        $transit = (string) $quotation->transit_time;
        $product = (string) $quotation->produto?->nome;
        $client = (string) $quotation->cliente?->nome;
        $reference = (string) $quotation->referencia;
        $measures = $factor ? [
            QuotationPdfData::number((float) $quotation->peso, 4),
            QuotationPdfData::number((float) $quotation->peso / 1000, 4),
            QuotationPdfData::number((float) $quotation->volume, 4),
        ] : [];

        $h = fn (float $width, string $text) => ceil(max(3, $pdf->getStringHeight($width, $text)));
        $rows = [
            'client' => max($h(95, $client), $h(47.5, $reference), $h(47.5, (string) $quotation->created_at)),
            'receipt' => $h(190, $receipt),
            'origin' => max($h(95, $origin), $h(47.5, $carrier)),
            'destination' => max($h(95, $destination), $h(47.5, $frequency)),
            'delivery' => $h(190, $delivery),
            'product' => $h(185, $product),
            'measures' => $measures ? max(array_map(fn (string $text) => $h(63.33, $text), $measures)) : 0,
        ];

        $pdf->SetDrawColor(...self::RED);
        $this->color($pdf, self::RED);
        $y = 40;
        $at = [];

        $block = function (string $row, array $cells) use ($pdf, $rows, &$y, &$at) {
            $height = $rows[$row] + self::LINE + 1;

            foreach ($cells as [$width, $label, $border, $x]) {
                $pdf->MultiCell($width, $height, $label, $border, 'L', false, 1, $x, $y, true);
            }

            $at[$row] = $y + self::LINE;
            $y += $height;
        };

        $block('client', [[95, 'Customer / Cliente', 'TBR', 10], [47.5, 'DMF Reference / Referência DMF', 'TBR', 105], [47.5, 'Date / Data', 'TB', 152.5]]);
        $block('receipt', [[190, 'Place of Receipt / Local de Recebimento', 'B', 10]]);
        $block('origin', [[95, 'Origin / Origem', 'BR', 10], [95, 'SS Line / Armador', 'B', 105]]);
        $block('destination', [[95, 'Destination / Destino', 'BR', 10], [95, 'Ship Frequency / Frequência do Navio', 'B', 105]]);
        $block('delivery', [[190, 'Place of Delivery / Local de Entrega', 'B', 10]]);

        $pdf->MultiCell(62.5, 9, 'Port of Transhipment / Transbordo', 'BR', 'L', false, 1, 10, $y, true);
        $pdf->MultiCell(62.5, self::LINE, 'Tempo de Transito Estimado (dias)', '', 'L', false, 1, 72.5, $y, true);
        $pdf->MultiCell(62.5, self::LINE + 1, 'Estimated Transit Time (days)', 'B', 'L', false, 1, 72.5, $y + 4, true);
        $pdf->MultiCell(65, 9, 'Effective Date / Data Efetiva', 'LB', 'L', false, 1, 135, $y, true);
        $pdf->MultiCell(62.5, 9, 'Validade / Validity', 'L', 'L', false, 1, 170, $y, true);
        $at['transshipment'] = $y + self::LINE;
        $y += 9;

        $block('product', [[190, 'Product / Produto', 'B', 10]]);

        if ($measures) {
            $block('measures', [[63.33, 'Peso (KG)', 'BR', 10], [63.33, 'Peso (TON)', 'BR', 73.33], [63.33, 'CBM (m3)', 'B', 136.66]]);
        }

        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::BLACK);
        $value = fn (float $width, float $height, string $text, float $x, float $y) => $pdf->MultiCell($width, $height, $text, 0, 'L', false, 0, $x, $y, true, 0, false, true, $height, 'M');

        $value(95, $rows['client'], $client, 15, $at['client']);
        $value(47.5, $rows['client'], $reference, 110, $at['client']);
        $value(47.5, $rows['client'], (string) $quotation->created_at?->format('d/m/Y'), 157.5, $at['client']);
        $value(190, $rows['receipt'], $receipt, 15, $at['receipt']);
        $value(95, $rows['origin'], $origin, 15, $at['origin']);
        $value(47.5, $rows['origin'], $carrier, 110, $at['origin']);
        $value(95, $rows['destination'], $destination, 15, $at['destination']);
        $value(47.5, $rows['destination'], $frequency, 110, $at['destination']);
        $value(190, $rows['delivery'], $delivery, 15, $at['delivery']);
        $value(62.5, 5, $transshipment, 15, $at['transshipment']);
        $value(47.5, 9, $transit, 120, $at['transshipment'] - 4);

        if ($quotation->effective_date) {
            $value(65, 5, $quotation->effective_date->format('d/m/Y'), 140, $at['transshipment']);
        }

        $value(62.5, 5, (string) $quotation->validade?->format('d/m/Y'), 175, $at['transshipment']);
        $value(185, $rows['product'], $product, 15, $at['product']);

        foreach ($measures as $position => $text) {
            $value(63.33, $rows['measures'], $text, 15 + $position * 63.33, $at['measures']);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function lclExpenses(TCPDF $pdf, array $data): void
    {
        $width = (190 - 72.5) / 3;
        $header = function (string $border) use ($pdf, $width) {
            $this->color($pdf, self::RED);
            $pdf->MultiCell(72.5, self::LINE, 'Despesas / Expenses', $border, 'C', true, 0, 10, '', true, 0, false, true, self::LINE, 'M');

            foreach (['VALOR W/M OU BL', 'VALOR MÍNIMO', 'VALOR TOTAL'] as $title) {
                $pdf->MultiCell($width, self::LINE, $title, 'LTB', 'C', true, 0, '', '', true, 0, false, true, self::LINE, 'M');
            }

            $pdf->Ln();
            $this->color($pdf, self::BLACK);
        };

        $this->section($pdf, 'Frete Marítimo /  Ocean Freight', 'T');
        $header('TB');
        $this->lclLines($pdf, [...$data['freight'], ...$data['others']], $width, true);

        if ($data['all_in'] !== '') {
            $pdf->Ln(2);
            $this->section($pdf, 'Inclusos no Frete / Fees Included in the Freight', 'TB');
            $this->color($pdf, self::BLACK);
            $this->included($pdf, $data['all_in']);
            $pdf->MultiCell(190, self::LINE, '', 'T', 'C', false, 0, 10, '', true);
        }

        foreach (['origin' => 'Taxas de Origem / Origin Fees', 'destination' => 'Taxas de Destino / Destination Fees'] as $key => $title) {
            if ($data[$key]) {
                $pdf->Ln(2);
                $this->section($pdf, $title, 'T');
                $header('TRB');
                $this->lclLines($pdf, $data[$key], $width, false);
                $pdf->MultiCell(190, self::LINE, '', 'T', 'C', false, 0, 10, '', true);
            }
        }
    }

    /**
     * No frete a altura da linha acompanha o nome da despesa; nas taxas é sempre a padrão.
     *
     * @param  list<array{label: string, values: list<string>}>  $lines
     */
    private function lclLines(TCPDF $pdf, array $lines, float $width, bool $grow): void
    {
        foreach ($lines as $line) {
            $height = $grow ? ceil(max(3, $pdf->getStringHeight(72.5, $line['label']))) : self::LINE;
            $this->makeRoom($pdf, $height);
            $pdf->MultiCell(72.5, $height, $line['label'], 'B', 'L', false, 0, 10, '', true, 0, false, true, $height, 'M');

            foreach ($line['values'] as $text) {
                $pdf->MultiCell($width, $height, $text, 'LB', 'R', false, 0, '', '', true, 0, false, true, $height, 'M');
            }

            $pdf->Ln();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fullExpenses(TCPDF $pdf, array $data): void
    {
        $width = 127.5 / max(1, count($data['containers']));
        $equipment = function () use ($pdf, $data, $width) {
            $y = $pdf->GetY();

            foreach ($data['containers'] as $position => $container) {
                $pdf->MultiCell($width, self::LINE, $container['name'], 'LTB', 'C', true, 0, 72.5 + $position * $width, $y, true, 0, false, true, self::LINE, 'M');
            }

            $pdf->Ln();
            $this->color($pdf, self::BLACK);
        };

        $this->section($pdf, 'Frete Marítimo /  Ocean Freight', 'T');
        $pdf->MultiCell(72.5, self::LINE, 'Despesas / Expenses', 'TB', 'C', true, 0, 10, '', true, 0, false, true, self::LINE, 'M');
        $pdf->MultiCell(62.5, self::LINE, '', 'T', 'L', false, 0, 10, '', false);
        $equipment();

        foreach ([...$data['freight'], ...$data['others']] as $line) {
            $height = ceil(max(3, $pdf->getStringHeight(62.5, $line['label'])));
            $this->fullLine($pdf, $line, $width, $height, 'B');
        }

        if ($data['all_in'] !== '') {
            $pdf->Ln(2);
            $this->section($pdf, 'Inclusos no Frete / Fees Included in the Freight', 'TB');
            $this->color($pdf, self::BLACK);

            foreach ($data['all_in_by_container'] as $text) {
                $this->included($pdf, $text);
            }

            $pdf->MultiCell(190, self::LINE, '', 'T', 'C', false, 0, 10, '', true);
        }

        // as taxas de origem só aparecem com equipamento; as de destino, mesmo sem ele
        foreach (['origin' => ['Taxas de Origem / Origin Fees', 'T', 'TBR'], 'destination' => ['Taxas de Destino / Destination Fees', 'TB', 'TB']] as $key => [$title, $border, $expensesBorder]) {
            if ($data[$key] && ($key === 'destination' || $data['containers'])) {
                $pdf->Ln(2);
                $this->section($pdf, $title, $border);
                $pdf->MultiCell(72.5, self::LINE, 'Despesas / Expenses', $expensesBorder, 'C', true, 0, 10, '', true, 0, false, true, self::LINE, 'M');
                $equipment();

                foreach ($data[$key] as $line) {
                    $this->fullLine($pdf, $line, $width, self::LINE, 'BR');
                }
            }
        }
    }

    /** @param  array{label: string, values: list<string>}  $line */
    private function fullLine(TCPDF $pdf, array $line, float $width, float $height, string $border): void
    {
        $this->makeRoom($pdf, $height);
        $pdf->MultiCell(62.5, $height, $line['label'], $border, 'L', false, 0, 10, '', true, 0, false, true, $height, 'M');

        foreach ($line['values'] as $position => $text) {
            $pdf->MultiCell($width, $height, $text, 'LB', 'R', false, 0, 72.5 + $position * $width, '', true, 0, false, true, $height, 'M');
        }

        $pdf->Ln();
    }

    /** A lista das despesas inclusas cresce com o texto: o legado a cortava na primeira linha, escondendo parte delas. */
    private function included(TCPDF $pdf, string $text): void
    {
        $this->makeRoom($pdf, max(self::LINE, $pdf->getStringHeight(190, $text)));
        $pdf->MultiCell(190, self::LINE, $text, 'B', 'L', false, 1, 10, '', true);
    }

    /** O quadro das observações, com a altura das linhas do texto. */
    private function notes(TCPDF $pdf, string $title): void
    {
        $text = (string) $this->quotation->observacao;

        if ($text === '') {
            return;
        }

        $height = 5 + $pdf->getNumLines($text, 180) * 3;

        if ($this->makeRoom($pdf, $height + 3)) {
            $this->color($pdf, self::RED);
        }

        $y = $pdf->GetY();
        $pdf->MultiCell(190, $height, $title, 1, 'C', false, 1, 10, $y + 3, true);
        $this->color($pdf, self::BLACK);
        $pdf->MultiCell(180, 0, $text, 0, 'L', false, 1, 15, $y + 5, true);
    }

    /** A segunda página da proposta: os avisos ao cliente brasileiro e o sigilo. */
    private function remarks(TCPDF $pdf, bool $msc): void
    {
        $this->color($pdf, self::RED);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->MultiCell(190, 0, 'Remarks for Brazilian Customer Only', 0, 'C', false, 0, 9, '', true);
        $pdf->Ln(10);
        $this->color($pdf, self::BLACK);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(180, 0, QuotationPdfClauses::IOF, 0, 'L', false, 0, 15, '', true);
        $pdf->Ln();
        $pdf->MultiCell(180, 0, QuotationPdfClauses::INSURANCE, 0, 'L', false, 1, 15, '', true);
        $pdf->Ln(3);

        if ($msc) {
            $pdf->MultiCell(180, 0, QuotationPdfClauses::MSC, 1, 'L', false, 0, 15, '', true);
            $pdf->Ln();
        }

        $pdf->Ln();
        $pdf->SetFont('Helvetica', '', 8);

        foreach (QuotationPdfClauses::REMARKS as $remark) {
            $pdf->MultiCell(180, 0, $remark, 0, 'L', false, 0, 15, '', true);
            $pdf->Ln();
        }

        $pdf->Ln(5);
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->MultiCell(180, 0, QuotationPdfClauses::CONFIDENTIALITY, 0, 'L', false, 0, 15, '', true);
    }

    /**
     * Abre outra página, com o mesmo topo, quando o bloco passaria do rodapé. A fonte e as cores do texto são mantidas.
     * Devolve se abriu.
     */
    private function makeRoom(TCPDF $pdf, float $height): bool
    {
        if ($pdf->GetY() + $height <= self::FOOTER_Y - 1) {
            return false;
        }

        [$family, $style, $size] = [$pdf->getFontFamily(), $pdf->getFontStyle(), $pdf->getFontSizePt()];
        $this->page($pdf);
        $pdf->SetFont($family, $style, $size);
        $pdf->SetDrawColor(...self::RED);
        $pdf->SetFillColor(...self::GRAY);
        $pdf->SetY(40);

        return true;
    }

    private function section(TCPDF $pdf, string $title, string $border): void
    {
        $this->makeRoom($pdf, self::LINE * 3);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, self::LINE, $title, $border, 'C', true, 1, 10, '', true, 0, false, true, self::LINE, 'M');
    }

    /** Porto - País (UN/LOCODE), como Porto e Paises do legado. */
    private function port(?Porto $port): string
    {
        if (! $port) {
            return '';
        }

        $country = DB::table('paises')->where('paises_id', $port->ref_pais)->first(['nome', 'uncode']);

        return $port->nome.' - '.$country?->nome.(filled($country?->uncode) ? " ({$country->uncode})" : '');
    }

    /** DestinoFinal::getEnderecoCompleto: endereço, zip code, cidade, estado e país; sem endereço, país e cidade. */
    private function finalDestination(CotacaoExpo $quotation): string
    {
        $final = $quotation->destino_final_id
            ? DB::table('destino_final as d')
                ->leftJoin('paises as p', 'p.paises_id', '=', 'd.pais_id')
                ->leftJoin('estados as e', 'e.estados_id', '=', 'd.estado_id')
                ->leftJoin('cidades as c', 'c.cidades_id', '=', 'd.cidade_id')
                ->where('d.destino_final_id', $quotation->destino_final_id)
                ->first(['d.endereco', 'd.zip_code', 'p.nome as pais', 'p.uncode', 'e.nome as estado', 'c.nome as cidade'])
            : null;

        if (! $final) {
            return '';
        }

        $country = filled($final->pais) ? $final->pais.(filled($final->uncode) ? " ({$final->uncode})" : '') : '';

        if (filled($final->endereco)) {
            return collect([$final->endereco, $final->zip_code, $final->cidade, $final->estado, $country])->filter(fn ($part) => filled($part))->implode(', ');
        }

        return $country === '' ? '' : collect([$country, $final->cidade])->filter(fn ($part) => filled($part))->implode(', ');
    }

    /** @param  array{int, int, int}  $rgb */
    private function color(TCPDF $pdf, array $rgb): void
    {
        $pdf->SetTextColor(...$rgb);
    }
}
