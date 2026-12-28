<?php

namespace App\Actions\CotacaoSeguro;

use App\Models\CotacaoSeguro;
use TCPDF;

/**
 * cotacaoSeguro/pdf (legado): "Cotação de Seguro de Transporte Internacional", nas mesmas posições, com os dados, o valor do
 * seguro com e sem as despesas de 10%, as observações e as condições gerais.
 *
 * Diferenças: o título sai em Helvetica negrito (o legado usa BebasNeue) e o ícone de aviso, que ficava nos uploads do legado,
 * não é desenhado. Por correção, o valor só com a cobertura aparece uma vez (o legado repetia o bloco), os valores do seguro saem na linha do
 * rótulo (o legado os desenhava em posição fixa) e as observações e as
 * condições que não cabem na página passam para uma página nova (o legado as cortava no pé da página).
 */
class QuotationPdf
{
    private const RED = [165, 29, 33];

    private const BOTTOM = 287;

    public function render(CotacaoSeguro $quotation): TCPDF
    {
        $quotation->loadMissing(['cliente', 'portoOrigem', 'portoDestino', 'moeda']);
        $money = fn (?float $value) => $quotation->moeda?->symbol.' '.number_format((float) $value, 2, ',', '.');

        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Cotação');
        $pdf->SetSubject('Documento de Cotação de Seguro');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetFillColor(209, 211, 212);
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->Image(resource_path('images/logo_head.png'), 18, 12, 30);

        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->SetTextColor(...self::RED);
        $pdf->MultiCell(150, 5, 'COTAÇÃO DE SEGURO DE TRANSPORTE INTERNACIONAL', 0, 'C', false, 1, 40, 20);
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->MultiCell(190, 5, now()->format('d/m/Y'), 0, 'R', false, 1, 10, 10);

        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetTextColor(0);
        $pdf->MultiCell(135, 5, (string) $quotation->cliente?->nome, 0, 'L', false, 0, 15, 38, false);
        $pdf->MultiCell(47.5, 5, (string) $quotation->referencia, 0, 'L', false, 0, 157.5, 38, false);
        $pdf->MultiCell(63, 5, CotacaoSeguro::GUARANTEES[$quotation->garantia] ?? '', 0, 'L', false, 0, 20, 62, false);
        $pdf->MultiCell(126, 5, (string) $quotation->mercadoria, 0, 'L', false, 0, 83, 62, false);
        $pdf->MultiCell(95, 5, 'Adequada', 0, 'L', false, 0, 20, 70, false);
        $pdf->MultiCell(95, 5, $quotation->tipo_transporte === 'm' ? 'Marítimo' : 'Aéreo', 0, 'L', false, 0, 115, 70, false);
        $pdf->MultiCell(95, 5, (string) $quotation->portoOrigem?->nome, 0, 'L', false, 0, 20, 78, false);
        $pdf->MultiCell(126, 5, (string) $quotation->portoDestino?->nome, 0, 'L', false, 0, 115, 78, false);
        $pdf->MultiCell(47.5, 5, $money($quotation->valor_fob), 0, 'L', false, 0, 20, 86, false);
        $pdf->MultiCell(47.5, 5, $money($quotation->valor_frete), 0, 'L', false, 0, 65, 86, false);
        $pdf->MultiCell(47.5, 5, $money($quotation->despesas), 0, 'L', false, 0, 112, 86, false);
        $pdf->MultiCell(47.5, 5, number_format((float) $quotation->franquia, 2, ',', '.').' %', 0, 'L', false, 0, 160, 86, false);

        $coverages = array_filter([
            'Com Cobertura de Guerra e Greve' => $quotation->cobertura,
            'Com Cobertura de Guerra e Greve + 10% de despesas' => $quotation->cobertura_despesa,
        ]);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetDrawColor(...self::RED);
        $pdf->SetTextColor(...self::RED);
        $pdf->MultiCell(190, 5, '', 'B', 'L', false, 1, 10, 30, true);
        $pdf->MultiCell(140, 8, 'Cliente', 'BR', 'L', false, 1, 10, 35, true);
        $pdf->MultiCell(50, 8, 'Referência', 'B', 'L', false, 1, 150, 35, true);
        $pdf->Ln(4);
        $pdf->MultiCell(190, 8, 'Ratificando nossos entendimentos e, com base nos dados informados por V.Sa., apresentamos nossa '
            .'cotação de seguro do referido embarque, conforme exposto abaixo:', 0, 'L', false, 1, 10, '', true);
        $pdf->Ln(4);
        $this->row($pdf, [[63.34, 'Garantias', 'TB'], [126.66, 'Mercadoria', 'TLB']]);
        $this->row($pdf, [[95, 'Embalagem', 'B'], [95, 'Tipo de Transporte', 'BL']]);
        $this->row($pdf, [[95, 'Origem', 'B'], [95, 'Destino', 'BL']]);
        $this->row($pdf, [[47.5, 'Valor FOB', 'B'], [47.5, 'Valor Frete', 'BL'], [47.5, 'Despesas (10%)', 'BL'], [47.5, 'Franquia', 'BL']]);

        if ($coverages) {
            $pdf->MultiCell(190, 5, 'Valor do Seguro', 0, 'C', true, 1, 10, '', true);

            foreach (array_values(array_keys($coverages)) as $index => $label) {
                $y = $pdf->GetY();
                $pdf->MultiCell(190, 8, $label, $index ? 'B' : 'TB', 'L', false, 1, 10, '', true);
                $this->value($pdf, $money($coverages[$label]), $y);
            }

            $pdf->Ln(count($coverages) > 1 ? 2 : 4);
        }

        $this->notes($pdf, (string) $quotation->observacao);
        $pdf->SetTextColor(...self::RED);
        $pdf->MultiCell(190, 8, 'Salientamos que este seguro não cobre valores de impostos e avarias no container. '
            .'Caso queira seguro com coberturas adicionais gentileza informar. ', 1, 'C', true, 1, 10, '', true);
        $pdf->Ln(2);

        $this->conditions($pdf);

        return $pdf;
    }

    /** O valor do seguro, em preto, à direita da linha do rótulo. */
    private function value(TCPDF $pdf, string $value, float $y): void
    {
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetTextColor(0);
        $pdf->MultiCell(60, 5, $value, 0, 'R', false, 0, 130, $y + 3);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(...self::RED);
        $pdf->SetY($y + 8);
    }

    /** @param  list<array{0: float, 1: string, 2: string}>  $cells */
    private function row(TCPDF $pdf, array $cells): void
    {
        $y = $pdf->GetY();
        $x = 10;

        foreach ($cells as [$width, $label, $border]) {
            $pdf->MultiCell($width, 8, $label, $border, 'L', false, 1, $x, $y, true);
            $x += $width;
        }
    }

    private function notes(TCPDF $pdf, string $notes): void
    {
        if ($notes === '') {
            return;
        }

        $pdf->SetFont('Helvetica', 'B', 8);
        $height = $pdf->getStringHeight(190, $notes) + 4;
        $this->makeRoom($pdf, $height);
        $y = $pdf->GetY();
        $pdf->MultiCell(190, $height, 'Observações', 1, 'C', false, 1, 10, '', true);
        $pdf->SetTextColor(0);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(180, 0, $notes, 0, 'C', false, 1, 15, $y + 3, true);
        $pdf->SetY($y + $height);
        $pdf->Ln(1);
    }

    /** As condições gerais e o que fazer em caso de avaria, como o texto fixo do legado. */
    private function conditions(TCPDF $pdf): void
    {
        $this->makeRoom($pdf, 60);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->SetTextColor(252, 3, 3);
        $pdf->MultiCell(190, 5, 'CONDIÇÕES GERAIS:', 0, 'C', false, 1, 10, '', true);
        $pdf->Ln(2);
        $pdf->SetTextColor(0);
        $pdf->MultiCell(190, 5, 'O SEGURO DEVERÁ SER CONTRATADO ANTES DO INÍCIO DO RISCO.', 0, 'L', false, 1, 10, '', true);
        $this->text($pdf, QuotationPdfClauses::GENERAL);
        $pdf->Ln(3.3);

        $this->makeRoom($pdf, 70);
        $pdf->SetTextColor(252, 3, 3);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->MultiCell(190, 10, 'QUANDO A SEGURADORA DEVE SER ACIONADA?', 0, 'C', false, 1, 10, $pdf->GetY() + 1, true);
        $pdf->Ln(1);
        $pdf->SetTextColor(0);
        $this->text($pdf, QuotationPdfClauses::DAMAGE);
    }

    private function text(TCPDF $pdf, string $html): void
    {
        $pdf->SetFont('Helvetica', '', 7.5);
        $pdf->writeHTMLCell(0, 0, '', '', nl2br($html), 0, 1, false, true, '', true);
    }

    private function makeRoom(TCPDF $pdf, float $height): void
    {
        if ($pdf->GetY() + $height > self::BOTTOM) {
            $pdf->AddPage();
            $pdf->Image(resource_path('images/logo_head.png'), 18, 12, 30);
            $pdf->SetY(30);
        }
    }
}
