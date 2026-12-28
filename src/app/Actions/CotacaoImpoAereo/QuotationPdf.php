<?php

namespace App\Actions\CotacaoImpoAereo;

use App\Models\CotacaoImpoAereo;
use App\Models\CotacaoImpoAereoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use TCPDF;

/**
 * cotacaoImpoAereo/pdf (legado): a "Proposta de Transporte Aéreo Internacional", com a origem, o frete aéreo, o destino, o
 * somatório por moeda (com o IOF, quando a cotação o mostra), o IOF estimado, as observações e os avisos, nas posições do legado.
 * Como no legado, as despesas ocultas e as inclusas no frete também são listadas, e o IOF usa a venda gravada (não o % do frete).
 *
 * Diferenças, por correção: o título sai em Helvetica negrito (o legado usa BebasNeue); a coluna de observação da origem traz a
 * observação das despesas (o legado lia a tabela da cotação marítima, de mesmo id, e a deixava vazia); uma despesa em % sem frete
 * aéreo na cotação vale zero (o legado parava com erro); e as linhas e os avisos que não cabem passam para uma página nova (o legado
 * os cortava no pé da página).
 */
class QuotationPdf
{
    private const RED = [165, 29, 33];

    private const BLACK = [0, 0, 0];

    private const BOTTOM = 287;

    private const BRL = 1;

    private const BRAZIL = 3;

    private const IOF_RATE = 0.035;

    private const NOTICES = '<font><br/><br/>
<strong>Os valores apresentados nesta proposta estão sujeitos a cobrança de IOF.</strong><br/>
Note que o transit time / rota acima informado é meramente ilustrativo e fornecido pela Cia Aérea estando sujeito a alteração sem aviso prévio, conforme decisão da Cia Aérea.<br/>
Validade: Frete válido para cargas embarcadas até a data mencionada no campo "Validade" acima (AWB ON BOARD DATE).<br/>
Note que os valores estimados acima são baseados no peso total / dimensões informadas. Caso haja qualquer alteração, os valores sofrerão mudanças.<br/>';

    private const TRIANGULAR = '
• Sujeito a aplicação de taxas na origem e destino<br/>
• Valores devem ser depositados sem desconto de tarifas bancárias. Taxas bancárias referentes a transferência internacional por conta do pagador, valores não inclusos na cotação.<br/>
• Seguro internacional não incluso no valor do frete.<br/>
• Frete pago na origem.<br/>
• Caso o importador ou exportador se recusem a efetuar o pagamento das taxas de origem ou destino, estes valores serão cobrados diretamente do contratante do frete no Brasil.<br/>
• Havendo solicitação de valores de seguro:<br/>
  - Salientamos que este seguro não cobre valores de impostos e avarias no container. Caso queira seguro com coberturas adicionais gentileza informar.<br/>
  - O SEGURO DEVERÁ SER CONTRATADO ANTES DO INÍCIO DO RISCO.<br/>
  - Em caso de avaria, o Segurado obriga-se a nos comunicar do evento antes da nacionalização da mercadoria, para que não perca o direito à indenização <br/>
    junto a Cia. Seguradora.<br/>
  - Sem cobertura para casos de molhadura.<br/>
  - Má estiva e mau acondicionamento da mercadoria (vício de origem) não é coberto pelo seguro de transporte.<br/>
  - Em casos de Vício Próprio não há cobertura de Seguro.<br/>
  - Condições de aceitação para mercadorias novas e sem uso.<br/>';

    private const CONFIDENTIALITY = '<br/></font><font size=4>Esta mensagem pode conter informação confidencial ou privilegiada e seu encaminhamento somente é possível mediante
autorização expressa do remetente, sendo seu sigilo protegido por lei. Se você recebeu esta mensagem,
somente a repasse com a expressa autorização do remetente. Caso não seja o correto destinatário ou a pessoa autorizada
a receber esta mensagem, igualmente não pode usar, copiar ou divulgar as informações nela contidas ou tomar
qualquer ação baseada nessas informações. Se você recebeu esta mensagem por engano, por favor, avise
imediatamente ao remetente, respondendo o e-mail e em seguida apague-a. Agradecemos sua cooperação.
</font>';

    /**
     * Os valores do PDF: as linhas de cada quadro, o somatório por moeda (já com o IOF quando a cotação o mostra) e o IOF estimado.
     *
     * @return array{
     *     origin: list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>,
     *     freight: list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>,
     *     destination: list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>,
     *     all_in: string,
     *     sums: array<string, float>,
     *     iof: array<string, float>,
     * }
     */
    public function data(CotacaoImpoAereo $quotation): array
    {
        $items = $quotation->items()->with(['expense.unity', 'saleCurrency'])->orderBy('cotacao_impo_aereo_item_id')->get();
        $factor = $quotation->fatorPeso();
        $freightItem = $items->firstWhere('despesa_id', CotacaoImpoAereo::AIR_FREIGHT);
        $freight = $freightItem ? $this->sale($freightItem, $factor, 0.0) : 0.0;

        $sums = [];
        $iof = [];

        // As moedas entram no somatório na ordem das seções do PDF, como no legado.
        foreach ($items->sortBy(fn (CotacaoImpoAereoItem $item) => array_search($item->tipo_despesa, ['o', 'f', 'd'], true)) as $item) {
            $symbol = (string) $item->saleCurrency?->symbol;
            $sums[$symbol] = ($sums[$symbol] ?? 0) + max($this->sale($item, $factor, $freight), (float) $item->venda_minimo);

            if ($item->iof && $item->valor_venda > 0 && (int) $item->moeda_venda_id !== self::BRL) {
                $value = $item->isWeightMeasure() ? $item->valor_venda * $factor : (float) $item->valor_venda;
                $value = $item->isWeightMeasure() && $value < $item->venda_minimo ? (float) $item->venda_minimo : $value;
                $iof[$symbol] = ($iof[$symbol] ?? 0) + $value * self::IOF_RATE;
            }
        }

        if ($quotation->mostra_somatorio_iof === 's') {
            $sums = collect($sums)->map(fn (float $sum, string $symbol) => $sum + ($iof[$symbol] ?? 0))->all();
        }

        $rows = fn (string $type) => $items
            ->where('tipo_despesa', $type)
            ->map(fn (CotacaoImpoAereoItem $item) => [
                'name' => (string) $item->expense?->label,
                'unit' => $item->perc > 0 ? $this->sale($item, $factor, $freight) : (float) $item->valor_venda,
                'total' => $this->sale($item, $factor, $freight),
                'minimum' => $item->venda_minimo > 0 ? (float) $item->venda_minimo : null,
                'currency' => (string) $item->saleCurrency?->symbol,
                'note' => (string) $item->observacao,
            ])
            ->values()
            ->all();

        return [
            'origin' => $rows('o'),
            'freight' => $rows('f'),
            'destination' => $rows('d'),
            'all_in' => $items->where('all_in', true)->map(fn (CotacaoImpoAereoItem $item) => (string) $item->expense?->label)->unique()->implode(', '),
            'sums' => $sums,
            'iof' => $iof,
        ];
    }

    public function render(CotacaoImpoAereo $quotation): TCPDF
    {
        $quotation->loadMissing(['cliente', 'ciaAerea', 'portoOrigem', 'portoDestino']);
        $data = $this->data($quotation);
        $incoterm = (string) DB::table('incoterm')->where('incoterm_id', $quotation->incoterm_id)->value('nome');

        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Cotação');
        $pdf->SetSubject('Documento de Cotação');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $this->newPage($pdf);
        $pdf->SetFont('Helvetica', 'B', 13);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(150, 5, 'PROPOSTA DE TRANSPORTE AÉREO INTERNACIONAL - '.$incoterm, 0, 'C', false, 1, 40, 20);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(190, 5, now()->format('d/m/Y'), 0, 'R', false, 1, 10, 10);

        $this->identification($pdf, $quotation);
        $pdf->SetFillColor(209, 211, 212);
        $pdf->Ln(5);

        if ($data['origin']) {
            $this->origin($pdf, $data['origin']);
        }

        $pdf->Ln();
        $this->freight($pdf, $data);
        $this->destination($pdf, $data['destination']);
        $this->sums($pdf, $data);
        $this->observation($pdf, (string) $quotation->observacao);
        $this->notices($pdf, $this->country($quotation->porto_origem_id) !== self::BRAZIL && $this->country($quotation->porto_destino_id) !== self::BRAZIL);

        return $pdf;
    }

    /** O logo do CotacaoImpoPdf, que o legado desenha em todas as páginas. */
    private function newPage(TCPDF $pdf): void
    {
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->Image(resource_path('images/logo_head.png'), 18, 12, 30);
    }

    private function identification(TCPDF $pdf, CotacaoImpoAereo $quotation): void
    {
        $port = function (?object $port) {
            $country = $port ? DB::table('paises')->where('paises_id', $port->ref_pais)->first() : null;

            return $port ? $port->nome.' - '.$country?->nome.(filled($country?->uncode) ? " ({$country->uncode})" : '') : '';
        };
        $number = fn (?float $value) => number_format((float) $value, 2, ',', '.');

        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::BLACK);

        // Os valores não refazem a altura da célula (reseth), como no legado: é o que os desce para baixo do rótulo.
        foreach ([
            [95, $quotation->cliente?->nome, 15, 37],
            [47.5, $quotation->fatura, 110, 37],
            [47.5, $quotation->referencia, 157.5, 37],
            [95, $port($quotation->portoOrigem), 15, 47],
            [47.5, $quotation->ciaAerea?->name, 110, 47],
            [95, $port($quotation->portoDestino), 15, 57],
            [47.5, $quotation->frequencia, 110, 57],
            [47.5, $quotation->rota, 15, 67],
            [47.5, $quotation->transit_time, 62.5, 67],
            [95, $quotation->validade?->format('d/m/Y'), 110, 67],
        ] as [$width, $text, $x, $y]) {
            $pdf->MultiCell($width, 5, (string) $text, 0, 'L', false, 0, $x, $y, false);
        }

        $pdf->SetDrawColor(...self::RED);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, '', 'B', 'L', false, 1, 10, 30, true);

        foreach ([
            [95, 'Cliente', 'BR', 10, 35], [47.5, 'Referência', 'BR', 105, 35], [47.5, 'Num. Proposta', 'B', 152.5, 35],
            [95, 'Local de Embarque', 'BR', 10, 45], [95, 'Cia Aérea', 'B', 105, 45],
            [95, 'Local de Destino', 'BR', 10, 55], [95, 'Frequência', 'B', 105, 55],
            [47.5, 'Rota', 'BR', 10, 65], [47.5, 'Tempo de Transito Estimado (dias)', 'BR', 57.5, 65], [95, 'Validade', 'B', 105, 65],
            [47.5, 'Peso (KGS)', 'BR', 10, 75], [47.5, 'Peso Cubado (KGS)', 'BR', 57.5, 75], [95, 'CBM', 'B', 105, 75],
        ] as [$width, $label, $border, $x, $y]) {
            $pdf->MultiCell($width, 10, $label, $border, 'L', false, 1, $x, $y, true);
        }

        $this->color($pdf, self::BLACK);
        $pdf->MultiCell(47.5, 5, $number($quotation->peso), 0, 'L', false, 0, 15, 75, false);
        $pdf->MultiCell(47.5, 5, $number($quotation->fatorPeso()), 0, 'L', false, 0, 62.5, 75, false);
        $pdf->MultiCell(95, 5, $number($quotation->volume), 0, 'L', false, 0, 110, 75, false);
        $pdf->Ln();
    }

    /** @param  list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>  $rows */
    private function origin(TCPDF $pdf, array $rows): void
    {
        $withNotes = collect($rows)->contains(fn (array $row) => $row['note'] !== '');
        $width = 127.5 / ($withNotes ? 4 : 3);

        $this->room($pdf, 15);
        $this->section($pdf, 'Taxas de Origem');
        $pdf->MultiCell(62.5, 5, 'Despesas', 'TBR', 'C', true, 0, 10, '', true);
        $this->header($pdf, $width, 'VALOR W/M OU AWB', $withNotes ? ['OBSERVAÇÃO'] : []);

        foreach ($rows as $row) {
            $this->room($pdf, 5);
            $pdf->MultiCell(62.5, 5, $row['name'], 'BR', 'L', false, 0, 10, '', true);
            $this->values($pdf, $width, $row);

            if ($withNotes) {
                $pdf->SetFont('Helvetica', '', 6);
                $pdf->MultiCell($width, 5, $row['note'], 'LBT', 'L', false, 0, '', '', true);
                $pdf->SetFont('Helvetica', '', 7);
            }

            $pdf->Ln();
        }
    }

    /** @param  array{freight: list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>, all_in: string}  $data */
    private function freight(TCPDF $pdf, array $data): void
    {
        $width = 127.5 / 3;

        $this->room($pdf, 15);
        $this->section($pdf, 'Frete Aéreo');
        $pdf->MultiCell(62.5, 10, '', 'T', 'L', false, 0, 10, $pdf->GetY(), false);
        $this->header($pdf, $width, 'VALOR W/M OU BL', reset: true);

        foreach ($data['freight'] as $row) {
            $this->room($pdf, 5);
            $pdf->MultiCell(62.5, 5, $row['name'], 'T', 'L', false, 0, 10, '', true);
            $this->values($pdf, $width, $row);
            $pdf->Ln();
        }

        if ($data['all_in'] !== '') {
            $this->room($pdf, 15);
            $pdf->MultiCell(190, 10, 'Inclusos no Frete: '.$data['all_in'], 'T', 'L', false, 1, 10, '', true);
            $pdf->MultiCell(190, 5, '', 'T', 'C', false, 0, 10, '', true);
            $pdf->Ln();
        } else {
            $pdf->MultiCell(190, 5, '', 'T', 'L', false, 1, 10, '', true);
        }
    }

    /** @param  list<array{name: string, unit: float, total: float, minimum: ?float, currency: string, note: string}>  $rows */
    private function destination(TCPDF $pdf, array $rows): void
    {
        $width = 127.5 / 3;

        $this->room($pdf, 15);
        $this->section($pdf, 'Taxas de Destino');
        $pdf->MultiCell(62.5, 5, 'Despesas', 'TBR', 'C', true, 0, 10, '', true);
        $this->header($pdf, $width, 'VALOR W/M OU BL');

        foreach ($rows as $row) {
            $this->room($pdf, 5);
            $pdf->MultiCell(62.5, 5, $row['name'], 'BR', 'L', false, 0, 10, '', true);
            $this->values($pdf, $width, $row);
            $pdf->Ln();
        }

        $pdf->Ln();
    }

    /** @param  array{sums: array<string, float>, iof: array<string, float>}  $data */
    private function sums(TCPDF $pdf, array $data): void
    {
        $width = 127.5 / 3;
        $money = fn (string $symbol, float $value) => $symbol.' '.number_format($value, 2, ',', '.');

        $this->room($pdf, 10);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, 'Somatório', 'B', 'C', true, 1, 10, '', true);
        $this->color($pdf, self::BLACK);

        foreach ($data['sums'] as $symbol => $sum) {
            $this->room($pdf, 5);
            $pdf->MultiCell(62.5, 5, 'Somatório de despesas em '.$symbol, 'BR', 'L', false, 0, '', '', true);
            $pdf->MultiCell($width, 5, $money((string) $symbol, $sum), 'B', 'R', false, 0, '', '', true);
            $pdf->MultiCell($width, 5, '', 'B', 'R', false, 0, '', '', true);
            $pdf->MultiCell($width, 5, '', 'B', 'R', false, 0, '', '', true);
            $pdf->Ln();
        }

        $pdf->Ln();
        $this->room($pdf, 10);
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, 'Cálculo estimado IOF (3,5%)', 'TB', 'C', true, 1, 10, '', true);
        $this->color($pdf, self::BLACK);

        $lines = collect($data['iof'])->map(fn (float $value, string $symbol) => $money($symbol, $value));

        foreach ($lines->whenEmpty(fn (Collection $none) => $none->push('Não há despesas com incidência de IOF')) as $line) {
            $this->room($pdf, 5);
            $pdf->MultiCell(190, 5, $line, 'B', 'C', false, 0, '', '', true);
            $pdf->Ln();
        }
    }

    private function observation(TCPDF $pdf, string $text): void
    {
        if ($text === '') {
            return;
        }

        $this->room($pdf, 8 + $pdf->getStringHeight(180, $text));
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 0, 'Observações', 'TLR', 'C', false, 1, 10, '', true);
        $this->color($pdf, self::BLACK);
        $pdf->MultiCell(190, 0, $text, 'BLR', 'L', false, 1, 10, '', true);
        $pdf->Ln();
    }

    /** O quadro cinza e os avisos do fim; o embarque triangular (origem e destino fora do Brasil) leva também as cláusulas dele. */
    private function notices(TCPDF $pdf, bool $triangular): void
    {
        $html = self::NOTICES.($triangular ? self::TRIANGULAR : '').self::CONFIDENTIALITY;

        $write = function (TCPDF $pdf) use ($html): void {
            $y = $pdf->GetY();
            $this->color($pdf, self::RED);
            $pdf->SetFont('Helvetica', 'B', 7);
            $pdf->MultiCell(190, 13, ' ', 1, 'C', true, 1, 10, $y + 10, true);
            $pdf->SetFont('Helvetica', '', 6.7);
            $pdf->writeHTMLCell(190, 0, 10, $y + 22, $html, '', 1, false, true, 'J', true);
        };

        $pdf->startTransaction();
        $write($pdf);

        if ($pdf->GetY() <= self::BOTTOM) {
            $pdf->commitTransaction();

            return;
        }

        $pdf->rollbackTransaction(true);
        $this->newPage($pdf);
        $pdf->SetY(20);
        $write($pdf);
    }

    /**
     * @param  list<string>  $extra
     */
    private function header(TCPDF $pdf, float $width, string $unit, array $extra = [], bool $reset = false): void
    {
        $y = $pdf->GetY();
        $this->color($pdf, self::RED);

        foreach ([$unit, 'VALOR TOTAL', 'VALOR MÍNIMO', ...$extra] as $position => $title) {
            $pdf->MultiCell($width, 5, $title, 'LT', 'C', true, 0, 72.5 + $position * $width, $y, $reset);
        }

        $pdf->SetFont('Helvetica', '', 7);
        $this->color($pdf, self::BLACK);
        $pdf->Ln();
    }

    /** @param  array{unit: float, total: float, minimum: ?float, currency: string}  $row */
    private function values(TCPDF $pdf, float $width, array $row): void
    {
        $money = fn (float $value) => $row['currency'].' '.number_format($value, 2, ',', '.');

        $pdf->MultiCell($width, 5, $money($row['unit']), 'LBT', 'R', false, 0, 72.5, '', true);
        $pdf->MultiCell($width, 5, $money($row['total']), 'LBT', 'R', false, 0, '', '', true);
        $pdf->MultiCell($width, 5, $row['minimum'] !== null ? $money($row['minimum']) : '', 'LBT', 'R', false, 0, '', '', true);
    }

    private function section(TCPDF $pdf, string $title): void
    {
        $this->color($pdf, self::RED);
        $pdf->MultiCell(190, 5, $title, 0, 'C', true, 1, 10, '', true);
    }

    /** Abre outra página quando o bloco passaria do pé dela. A fonte do bloco é mantida; o texto volta ao preto das linhas. */
    private function room(TCPDF $pdf, float $height): void
    {
        if ($pdf->GetY() + $height <= self::BOTTOM) {
            return;
        }

        [$family, $style, $size] = [$pdf->getFontFamily(), $pdf->getFontStyle(), $pdf->getFontSizePt()];
        $this->newPage($pdf);
        $pdf->SetFont($family, $style, $size);
        $this->color($pdf, self::BLACK);
        $pdf->SetY(30);
    }

    /** getVenda (legado): W/M é a venda vezes o fator, no mínimo a venda mínima; em % é a parte do frete aéreo. */
    private function sale(CotacaoImpoAereoItem $item, float $factor, float $freight): float
    {
        return match (true) {
            $item->isWeightMeasure() => max($item->valor_venda * $factor, (float) $item->venda_minimo),
            $item->perc > 0 => $freight * $item->perc / 100,
            default => (float) $item->valor_venda,
        };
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
