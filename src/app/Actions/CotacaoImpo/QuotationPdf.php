<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use Illuminate\Support\Facades\DB;
use TCPDF;

/**
 * geraPdfCotacaoImpo (legado), só o desenho, nas mesmas posições: a primeira página com os dados, as taxas, os somatórios, as
 * observações e os avisos, e a segunda com as cláusulas. Os valores vêm de QuotationPdfData.
 *
 * Diferenças: o título sai em Helvetica negrito (o legado usa BebasNeue), as colunas seguem a ordem de inclusão dos equipamentos
 * (o legado não ordenava, e a tabela MyISAM podia devolver invertido) e, por correção, as observações e os avisos que não cabem
 * na primeira página passam para uma página nova (o legado os cortava no pé da página).
 */
class QuotationPdf
{
    private const RED = [165, 29, 33];

    private const BLACK = [0, 0, 0];

    private const GRAY = [209, 211, 212];

    private const BRAZIL = 3;

    private const MSC = 13;

    /** Portos de destino com o aviso da DTA na cotação fracionada. */
    private const DTA_PORTS = [196, 1153, 291, 341, 650, 436, 881, 948];

    /** Largura das colunas de valores, à direita do nome da despesa. */
    private const VALUES_WIDTH = 127.5;

    private const VALUES_X = 72.5;

    private const LCL = QuotationPdfData::LCL_EQUIPMENT;

    public function __construct(private QuotationPdfData $values) {}

    public function render(CotacaoImpo $quotation): TCPDF
    {
        $quotation->loadMissing(['cliente', 'armador', 'portoOrigem', 'portoDestino']);
        $data = ($this->values)($quotation);
        $incoterm = (string) DB::table('incoterm')->where('incoterm_id', $quotation->incoterm_id)->value('nome');

        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Cotação');
        $pdf->SetSubject('Documento de Cotação');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $this->page($pdf, $incoterm, 15);
        $this->identification($pdf, $quotation, $data['lcl']);
        $this->color($pdf, self::RED);
        $pdf->SetFillColor(...self::GRAY);

        if ($data['origin']) {
            $data['lcl'] ? $this->lclOrigin($pdf, $data) : $this->fullOrigin($pdf, $data);
            $pdf->Ln();
        }

        $this->section($pdf, 'Frete Marítimo', 'TB');
        $data['lcl'] ? $this->lclFreight($pdf, $data) : $this->fullFreight($pdf, $data);

        if ($data['all_in'] !== '') {
            $pdf->MultiCell(190, 10, 'Inclusos no Frete: '.$data['all_in'], 'T', 'L', false, 1, 10, '', true);
            $pdf->MultiCell(190, 5, '', 'T', 'C', false, 0, 10, '', true);
        }

        $this->section($pdf, 'Taxas de Destino', 'T');
        $pdf->MultiCell(62.5, 5, 'Despesas', 'TBR', 'C', true, 0, 10, '', true);
        $data['lcl'] ? $this->lclDestination($pdf, $data) : $this->fullDestination($pdf, $data);
        $pdf->Ln(3);

        $this->sums($pdf, $quotation, $data);

        if (! $data['lcl']) {
            $this->fullOws($pdf, $data);
        }

        $this->note($pdf, $incoterm, 'Observações', (string) $quotation->observacao);
        $this->note($pdf, $incoterm, 'Contato dos Agentes', (string) $quotation->ctt_agente);

        $triangular = $this->country($quotation->porto_origem_id) !== self::BRAZIL && $this->country($quotation->porto_destino_id) !== self::BRAZIL;
        $this->notices($pdf, $incoterm, $quotation, $data['lcl'], $triangular);

        $this->page($pdf, $incoterm, 20);
        $pdf->MultiCell(0, 0, 'Num. Proposta: '.$quotation->referencia, 0, 'R', false, 1, 20, 14, true);
        $pdf->Ln(20);
        $this->clauses($pdf, (int) $quotation->armador_id === self::MSC, $triangular);

        return $pdf;
    }

    /** O topo das duas páginas: logo, título, data e número da página. */
    private function page(TCPDF $pdf, string $incoterm, int $titleY): void
    {
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->Image(resource_path('images/logo_head.png'), 18, 12, 30);
        $pdf->SetFont('Helvetica', 'B', 13);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(150, 5, 'PROPOSTA DE TRANSPORTE INTERNACIONAL - '.$incoterm, 0, 'C', false, 1, 40, $titleY);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(190, 5, now()->format('d/m/Y'), 0, 'R', false, 1, 10, 10);
        $pdf->MultiCell(0, 0, 'Página '.$pdf->getAliasNumPage().'/'.$pdf->getAliasNbPages(), 0, 'L', false, 1, 10, 10);
    }

    private function identification(TCPDF $pdf, CotacaoImpo $quotation, bool $lcl): void
    {
        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::BLACK);

        $port = function (?object $port) {
            $country = $port ? DB::table('paises')->where('paises_id', $port->ref_pais)->first() : null;

            return $port ? $port->nome.' - '.$country?->nome.(filled($country?->uncode) ? " ({$country->uncode})" : '') : '';
        };
        $date = fn (string $column) => $quotation->{$column}?->format('d/m/Y');

        foreach ([
            [95, $quotation->cliente?->nome, 15, 32],
            [47.5, $quotation->fatura, 110, 32],
            [47.5, $quotation->referencia, 157.5, 32],
            [95, $port($quotation->portoOrigem), 15, 42],
            [47.5, $quotation->mostra_armador ? $quotation->armador?->nome : '', 110, 42],
            [95, $port($quotation->portoDestino), 15, 52],
            [47.5, $quotation->frequencia, 110, 52],
            [47.5, $quotation->transbordo, 15, 62],
            [47.5, $quotation->transit_time, 62.5, 62],
            [47.5, $quotation->free_time, 110, 62],
        ] as [$width, $text, $x, $y]) {
            $pdf->MultiCell($width, 5, (string) $text, 0, 'L', false, 0, $x, $y, false);
        }

        if ($date('validade') && $date('validade_max')) {
            $pdf->MultiCell(47.5, 5, 'de '.$date('validade'), 0, 'L', false, 0, 157.5, 62, false);
            $pdf->MultiCell(47.5, 5, 'até '.$date('validade_max'), 0, 'L', false, 0, 175, 62, false);
        } elseif ($date('validade_max')) {
            $pdf->MultiCell(47.5, 5, 'até '.$date('validade_max'), 0, 'L', false, 0, 157.5, 62, false);
        }

        $pdf->SetDrawColor(...self::RED);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, '', 'B', 'L', false, 1, 10, 25, true);

        foreach ([
            [95, 'Cliente', 'BR', 10, 30], [47.5, 'Referência', 'BR', 105, 30], [47.5, 'Num. Proposta', 'B', 152.5, 30],
            [95, 'Porto de Embarque', 'BR', 10, 40], [95, 'Armador', 'B', 105, 40],
            [95, 'Porto de Destino', 'BR', 10, 50], [95, 'Frequência do Navio', 'B', 105, 50],
            [47.5, 'Transbordo', 'BR', 10, 60], [47.5, 'Tempo de Transito Estimado (dias)', 'BR', 57.5, 60],
            [47.5, 'Free Time Demurrage (dias)', 'BR', 105, 60], [47.5, 'Validade (BL on board date)', 'B', 152.5, 60],
        ] as [$width, $label, $border, $x, $y]) {
            $pdf->MultiCell($width, 10, $label, $border, 'L', false, 1, $x, $y, true);
        }

        if ($lcl) {
            $pdf->MultiCell(95, 10, 'Peso (toneladas)', 'BR', 'L', false, 1, 10, 70, true);
            $pdf->MultiCell(95, 10, 'CBM (metros cúbicos)', 'B', 'L', false, 1, 105, 70, true);
            $this->color($pdf, self::BLACK);
            $pdf->MultiCell(95, 5, QuotationPdfData::number((float) $quotation->peso), 0, 'L', false, 0, 15, 70, false);
            $pdf->MultiCell(95, 5, QuotationPdfData::number((float) $quotation->volume), 0, 'L', false, 0, 110, 70, false);
            $pdf->Ln();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function lclOrigin(TCPDF $pdf, array $data): void
    {
        $this->originTitle($pdf);
        $notes = collect($data['origin'])->contains(fn (array $line) => ($line['cells'][self::LCL]['note'] ?? '') !== '');
        $width = self::VALUES_WIDTH / ($notes ? 4 : 3);
        $y = $pdf->GetY();

        $pdf->MultiCell(62.5, 5, 'Despesas', 'TB', 'C', true, 0, 10, $y, false);
        $this->lclHeader($pdf, $width, $y, true, $notes ? ['OBSERVAÇÃO'] : []);
        $pdf->Ln();
        $this->color($pdf, self::BLACK);

        foreach ($data['origin'] as $line) {
            $cell = $line['cells'][self::LCL] ?? null;
            $pdf->MultiCell(62.5, 5, $line['label'], 'BR', 'L', false, 0, 10, '', true);
            $this->value($pdf, $width, $cell['sale'] ?? '');
            $this->value($pdf, $width, $cell['total'] ?? '');
            $this->value($pdf, $width, isset($cell['minimum']) ? 'Mínimo: '.$cell['minimum'] : '');

            if ($notes) {
                $this->observation($pdf, $width, $cell['note'] ?? '');
            }

            $pdf->Ln();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fullOrigin(TCPDF $pdf, array $data): void
    {
        $this->originTitle($pdf);
        $containers = $data['containers'];
        $count = max(count($containers), 1);
        $notes = collect($data['origin'])->flatMap(fn (array $line) => $line['cells'])->contains(fn (array $cell) => $cell['note'] !== '');
        $width = self::VALUES_WIDTH / ($notes ? $count + 1 : $count);

        $pdf->MultiCell(62.5, 5, 'Despesas', 'TBR', 'C', true, 0, 10, '', true);
        $this->equipmentHeader($pdf, $containers, $width, $pdf->GetY(), 'LT', false);
        $this->color($pdf, self::BLACK);

        foreach ($data['origin'] as $line) {
            $pdf->Ln();
            $pdf->MultiCell(62.5, 5, $line['label'], 'BR', 'L', false, 0, 10, '', true);

            foreach ($containers as $container) {
                $this->value($pdf, $width, $line['cells'][$container['type']]['sale'] ?? '');
            }

            if ($notes) {
                // A observação é a da coluna do último equipamento, como no legado.
                $this->observation($pdf, $width, $line['cells'][$containers[$count - 1]['type'] ?? 0]['note'] ?? '');
            }
        }
    }

    private function originTitle(TCPDF $pdf): void
    {
        $pdf->Ln(5);
        $this->section($pdf, 'Taxas de Origem', 'T');
    }

    /** @param  array<string, mixed>  $data */
    private function lclFreight(TCPDF $pdf, array $data): void
    {
        $width = self::VALUES_WIDTH / 3;
        $y = $pdf->GetY();
        $pdf->MultiCell(62.5, 10, '', 'T', 'L', false, 1, 10, $y, false);
        $this->lclHeader($pdf, $width, $y, true);
        $pdf->Ln();
        $y = $pdf->GetY();
        $this->color($pdf, self::BLACK);

        // Os nomes saem na mesma linha, um sobre o outro, como no legado.
        foreach ($data['freight']['names'] as $name) {
            $pdf->MultiCell(62.5, 5, $name, 'TB', 'L', false, 1, 10, $y, true);
        }

        $freight = $data['freight']['values'][self::LCL];
        $pdf->MultiCell($width, 5, $freight['unit'], 'LTB', 'R', false, 0, self::VALUES_X, $y, true);
        $this->value($pdf, $width, $freight['total'], 'LTB');
        $this->value($pdf, $width, (string) $freight['minimum'], $freight['minimum'] ? 'LTB' : 'LT');

        // O legado testa a coleção do combustível, que vale como verdadeira mesmo vazia: estas quebras acontecem sempre.
        $pdf->Ln();
        $y = $pdf->GetY();
        $pdf->Ln();

        foreach ($data['fuel']['names'] as $name) {
            $pdf->MultiCell(62.5, 5, $name, 'TB', 'L', false, 1, 10, $y, true);

            foreach ($data['containers'] as $position => $container) {
                $fuel = $data['fuel']['values'][$container['type']];
                $x = self::VALUES_X + $position * $width;
                $pdf->MultiCell($width, 5, $fuel['cost'], 'LTB', 'R', false, 0, $x, $y, true);
                $belowMinimum = $fuel['sum'] < $fuel['minimum_sum'] && $fuel['minimum_sum'] > 0;
                $this->value($pdf, $width, $belowMinimum ? (string) $fuel['minimum'] : $fuel['accumulated'], 'LTB');
                $this->value($pdf, $width, (string) $fuel['minimum'], 'LTB');
                $pdf->Ln();
            }

            $y = $pdf->GetY();

            if (! $data['ows']) {
                $pdf->Ln();
            }
        }

        if (! $data['ows']) {
            return;
        }

        foreach ($data['ows'] as $row) {
            $pdf->MultiCell(62.5, 5, $row['label'], 'TBR', 'L', false, 0, 10, $y, true);
            $pdf->MultiCell($width, 5, $row['unit'], 'TBR', 'R', false, 0, self::VALUES_X, '', true);
            $this->value($pdf, $width, $row['total'], 'TBR');
            $this->value($pdf, $width, $row['minimum'], 'TB');
            $pdf->Ln();
            $y = $pdf->GetY();
        }

        $pdf->Ln();
    }

    /** @param  array<string, mixed>  $data */
    private function fullFreight(TCPDF $pdf, array $data): void
    {
        $containers = $data['containers'];
        $width = self::VALUES_WIDTH / max(count($containers), 1);
        $y = $pdf->GetY();
        $pdf->MultiCell(62.5, 10, '', 'B', 'L', false, 1, 10, $y, false);
        $this->equipmentHeader($pdf, $containers, $width, $y, 'LTB', true);
        $pdf->Ln();
        $y = $pdf->GetY();
        $this->color($pdf, self::BLACK);

        foreach ($data['freight']['names'] as $name) {
            $pdf->MultiCell(62.5, 5, $name, 'TB', 'L', false, 1, 10, $y, true);

            foreach ($containers as $position => $container) {
                $pdf->MultiCell($width, 5, $data['freight']['values'][$container['type']]['unit'], 'LTB', 'R', false, 0, self::VALUES_X + $position * $width, $y, true);
                $pdf->Ln();
            }

            $y = $pdf->GetY();
        }

        // Como no fracionado, a quebra do bloco do combustível acontece mesmo sem combustível.
        $pdf->Ln();

        foreach ($data['fuel']['names'] as $name) {
            $pdf->MultiCell(62.5, 5, $name, 'T', 'L', false, 1, 10, $y, true);

            foreach ($containers as $position => $container) {
                $pdf->MultiCell($width, 5, $data['fuel']['values'][$container['type']]['accumulated'], 'LT', 'R', false, 0, self::VALUES_X + $position * $width, $y, true);
                $pdf->Ln();
            }

            $y = $pdf->GetY();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function lclDestination(TCPDF $pdf, array $data): void
    {
        $width = self::VALUES_WIDTH / 3;
        $this->lclHeader($pdf, $width, $pdf->GetY(), false);
        $this->color($pdf, self::BLACK);

        foreach ($data['destination'] as $line) {
            $cell = $line['cells'][self::LCL] ?? null;
            $pdf->Ln();
            $pdf->MultiCell(62.5, 5, $line['label'], 'BR', 'L', false, 0, 10, '', true);
            $this->value($pdf, $width, $cell['sale'] ?? '');
            $this->value($pdf, $width, $cell['total'] ?? '');
            $this->value($pdf, $width, isset($cell['minimum']) ? 'Mínimo: '.$cell['minimum'] : '');
        }

        $pdf->Ln();
    }

    /** @param  array<string, mixed>  $data */
    private function fullDestination(TCPDF $pdf, array $data): void
    {
        $containers = $data['containers'];
        $width = self::VALUES_WIDTH / max(count($containers), 1);
        $this->equipmentHeader($pdf, $containers, $width, $pdf->GetY(), 'LT', false);
        $this->color($pdf, self::BLACK);

        foreach ($data['destination'] as $line) {
            $pdf->Ln();
            $pdf->MultiCell(62.5, 5, $line['label'], 'BR', 'L', false, 0, 10, '', true);

            foreach ($containers as $container) {
                $this->value($pdf, $width, $line['cells'][$container['type']]['sale'] ?? '');
            }
        }

        $pdf->Ln();
    }

    /**
     * O somatório do fracionado, o IOF estimado e o somatório geral.
     *
     * @param  array<string, mixed>  $data
     */
    private function sums(TCPDF $pdf, CotacaoImpo $quotation, array $data): void
    {
        if ($data['lcl'] && $quotation->mostra_somatorio === 's') {
            $this->color($pdf, self::RED);
            $pdf->Ln();
            $pdf->MultiCell(190, 5, 'Somatório', 'B', 'C', true, 1, 10, '', true);
            $this->color($pdf, self::BLACK);
            $width = self::VALUES_WIDTH / 3;

            foreach ($data['subtotals'] as $symbol => $value) {
                $pdf->MultiCell(62.5, 5, 'Somatório de despesas em '.$symbol, 'BR', 'L', false, 0, '', '', true);
                $this->value($pdf, $width, $symbol.' '.QuotationPdfData::number($value), 'B');
                $this->value($pdf, $width, '', 'B');
                $this->value($pdf, $width, '', 'B');
                $pdf->Ln();
            }

            $pdf->Ln();
        }

        if ($quotation->mostra_somatorio_iof === 's') {
            $this->color($pdf, self::RED);
            $pdf->MultiCell(190, 5, 'Cálculo estimado IOF (3,5%) ', 'TB', 'C', true, 1, 10, '', true);
            $this->color($pdf, self::BLACK);

            foreach ($data['iof'] as $symbol => $value) {
                $pdf->MultiCell(190, 5, $symbol.' '.QuotationPdfData::number($value), 'B', 'C', false, 0, '', '', true);
                $pdf->Ln();
            }

            $pdf->Ln();
        }

        if ($quotation->mostra_somatorio !== 's') {
            return;
        }

        $this->color($pdf, self::RED);
        $equipment = collect($data['containers'])->map(fn (array $container) => $container['quantity'].'x'.$container['name'])->implode(', ');
        $bls = max((int) $quotation->qtd_bl, 1);
        $pdf->MultiCell(190, 5, "Somatório considerando {$bls} BLs e os seguintes equipamentos: {$equipment}", 'TB', 'C', true, 1, 10, '', true);
        $this->color($pdf, self::BLACK);

        foreach ($data['totals'] as $symbol => $value) {
            $pdf->MultiCell(62.5, 5, 'Somatório de despesas em '.$symbol, 'B', 'L', false, 0, '', '', true);
            $pdf->MultiCell(self::VALUES_WIDTH, 5, $symbol.' '.QuotationPdfData::number($value), 'LB', 'C', false, 0, '', '', true);
            $pdf->Ln();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fullOws(TCPDF $pdf, array $data): void
    {
        $this->color($pdf, self::BLACK);
        $pdf->Ln(5);

        if (! $data['ows']) {
            return;
        }

        $this->color($pdf, self::RED);
        $pdf->Ln(5);
        $pdf->MultiCell(190, 5, 'OWS (Over Weigth Surcharge)', 0, 'C', true, 0, 10, '', true);
        $pdf->Ln();
        $this->color($pdf, self::BLACK);

        foreach ($data['ows'] as $row) {
            $pdf->MultiCell(47.5, 5, (string) $row['equipment'], 'TBR', 'L', false, 0, 10, '', true);
            $pdf->MultiCell(47.5, 5, $row['total'], 'TBR', 'R', false, 0, 57.5, '', true);
            $pdf->MultiCell(95, 5, $row['note'], 'TB', 'L', false, 0, 105, '', true);
            $pdf->Ln();
        }
    }

    private function note(TCPDF $pdf, string $incoterm, string $title, string $text): void
    {
        $this->color($pdf, self::RED);

        if ($text !== '') {
            $pdf->Ln(2);
            $pdf->SetFont('Helvetica', 'B', 8);
            $this->makeRoom($pdf, $incoterm, $pdf->getStringHeight(190, $title) + $pdf->getStringHeight(190, $text), self::RED);
            $pdf->MultiCell(190, 0, $title, 'TLR', 'C', false, 1, 10, '', true);
            $pdf->SetFont('Helvetica', '', 8);
            $this->color($pdf, self::BLACK);
            $pdf->MultiCell(190, 0, $text, 'BLR', 'C', false, 0, 10, '', true);
        }

        $pdf->Ln(5);
    }

    /** Os quadros de avisos do fim da primeira página; o embarque triangular só leva o do boleto. */
    private function notices(TCPDF $pdf, string $incoterm, CotacaoImpo $quotation, bool $lcl, bool $triangular): void
    {
        if (! $triangular) {
            $this->color($pdf, self::BLACK);
            $pdf->SetFont('Helvetica', 'B', 6.8);
            $pdf->Ln();

            if ($lcl && in_array((int) $quotation->porto_destino_id, self::DTA_PORTS, true)) {
                $this->box($pdf, $incoterm, QuotationPdfClauses::SANTOS_DTA);
                $pdf->Ln();
                $pdf->Ln(2);
            }

            $this->box($pdf, $incoterm, $lcl ? QuotationPdfClauses::LCL_NOTES : QuotationPdfClauses::FCL_NOTES);
            $lcl ? $pdf->Ln(2) : $pdf->Ln();
        }

        $pdf->Ln();
        $this->box($pdf, $incoterm, QuotationPdfClauses::BOLETO);
    }

    private function clauses(TCPDF $pdf, bool $msc, bool $triangular): void
    {
        $text = QuotationPdfClauses::GENERAL
            .($triangular ? QuotationPdfClauses::DEMURRAGE_TRIANGULAR : QuotationPdfClauses::DEMURRAGE)
            .QuotationPdfClauses::PAYMENT
            .($triangular ? QuotationPdfClauses::TRIANGULAR : '')
            .QuotationPdfClauses::CONFIDENTIALITY;

        $this->color($pdf, self::BLACK);
        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->MultiCell(190, 0, QuotationPdfClauses::EMPHASIS, 0, 'L', false, 0, 9, '', true);
        $pdf->Ln();
        $pdf->SetFont('Helvetica', '', 7);

        if ($msc) {
            $this->color($pdf, self::RED);
            $pdf->MultiCell(190, 0, QuotationPdfClauses::MSC, 0, 'J', false, 0, 9, '', true);
            $this->color($pdf, self::BLACK);
            $pdf->Ln();
        }

        $pdf->MultiCell(190, 0, $text, 0, 'J', false, 0, 9, '', true);
    }

    private function box(TCPDF $pdf, string $incoterm, string $text): void
    {
        $this->makeRoom($pdf, $incoterm, $pdf->getStringHeight(190, $text), self::BLACK);
        $pdf->MultiCell(190, 0, $text, 1, 'L', false, 0, 10, '', true);
    }

    /**
     * Abre outra página, com o mesmo topo, quando o bloco passaria do pé dela. A fonte do bloco é mantida.
     *
     * @param  array{int, int, int}  $color
     */
    private function makeRoom(TCPDF $pdf, string $incoterm, float $height, array $color): void
    {
        if ($pdf->GetY() + $height <= $pdf->getPageHeight() - 1) {
            return;
        }

        [$family, $style, $size] = [$pdf->getFontFamily(), $pdf->getFontStyle(), $pdf->getFontSizePt()];
        $this->page($pdf, $incoterm, 15);
        $pdf->SetFont($family, $style, $size);
        $this->color($pdf, $color);
        $pdf->SetY(32);
    }

    private function section(TCPDF $pdf, string $title, string $border): void
    {
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, $title, $border, 'C', true, 1, 10, '', true);
    }

    /**
     * O $reset é o reseth de cada cabeçalho no legado: sem ele o texto herda a altura da célula anterior, e a página muda de altura.
     *
     * @param  list<string>  $extra
     */
    private function lclHeader(TCPDF $pdf, float $width, float $y, bool $reset, array $extra = []): void
    {
        foreach (['VALOR W/M OU BL', 'VALOR TOTAL', 'VALOR MÍNIMO', ...$extra] as $position => $title) {
            $pdf->MultiCell($width, 5, $title, 'LT', 'C', true, 0, self::VALUES_X + $position * $width, $y, $reset);
        }
    }

    /** @param  list<array{name: ?string}>  $containers */
    private function equipmentHeader(TCPDF $pdf, array $containers, float $width, float $y, string $border, bool $reset): void
    {
        foreach ($containers as $position => $container) {
            $pdf->MultiCell($width, 5, (string) $container['name'], $border, 'C', true, 0, self::VALUES_X + $position * $width, $y, $reset);
        }
    }

    private function value(TCPDF $pdf, float $width, string $text, string $border = 'LBT'): void
    {
        $pdf->MultiCell($width, 5, $text, $border, 'R', false, 0, '', '', true);
    }

    private function observation(TCPDF $pdf, float $width, string $text): void
    {
        $pdf->SetFont('Helvetica', '', 6);
        $pdf->MultiCell($width, 5, $text, 'LBT', 'L', false, 0, '', '', true);
        $pdf->SetFont('Helvetica', '', 7);
    }

    private function country(?int $port): ?int
    {
        $country = DB::table('porto')->where('porto_id', $port)->value('ref_pais');

        return $country === null ? null : (int) $country;
    }

    /** @param  array{int, int, int}  $rgb */
    private function color(TCPDF $pdf, array $rgb): void
    {
        $pdf->SetTextColor(...$rgb);
    }
}
