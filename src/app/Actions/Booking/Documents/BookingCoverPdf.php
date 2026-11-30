<?php

namespace App\Actions\Booking\Documents;

use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TCPDF;

/**
 * booking/impressaoCapa (legado), "Capa Processo": a folha de rosto da pasta (HBL, MBL, número, navio, rota e partes) e a Billing
 * Instruction no layout da capa, com campos em branco para preencher à mão. Os dados da segunda página vêm de BillingInstruction.
 *
 * Diferenças do legado: a altura das linhas acompanha o texto (a fixa sobrepunha o que quebrava) e "Saler" virou "Seller".
 */
class BookingCoverPdf
{
    /** Embarque::getBillingName (legado): aqui o Free In sai "FI", diferente da Billing Instruction. */
    private const BILLING = ['a' => 'PA', 'c' => 'CC', 'p' => 'PP', 's' => 'SEG', 'f' => 'FI'];

    public function __construct(private BillingInstruction $instruction) {}

    public static function allows(Embarque $booking): bool
    {
        return in_array($booking->tipo_embarque, ['m', 'a'], true) && $booking->finalizado !== 'c';
    }

    public function __invoke(Embarque $booking): StreamedResponse
    {
        $pdf = $this->render($booking);

        return response()->streamDownload(
            fn () => print ($pdf->Output('', 'S')),
            'capa_'.str_replace(['/', '\\'], '-', (string) $booking->booking).'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function render(Embarque $booking): TCPDF
    {
        $data = ($this->instruction)($booking);

        $pdf = new TCPDF('P', 'mm', 'A4', true);
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics - Capa de Processo e Billing Instructions');
        $pdf->SetHeaderMargin(15);
        $pdf->setImageScale(4);
        $pdf->setPrintHeader(false);

        $this->cover($pdf, $booking, $data);
        $this->billing($pdf, $booking, $data);

        return $pdf;
    }

    /** @param  array<string, mixed>  $data */
    private function cover(TCPDF $pdf, Embarque $booking, array $data): void
    {
        $pdf->AddPage();
        $pdf->SetMargins(10, 10);
        $pdf->SetAutoPageBreak(true, 7);

        $pdf->SetFont('Helvetica', 'I', 22);
        $pdf->MultiCell(0, 0, 'DMF LOGISTICS DO BRASIL LTDA', 1, 'C', false, 1, 5, 5, false);
        $pdf->Ln(1);

        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(162, 5, 'Responsável:', 0, 'R', false, 0, '', '', true);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(0, 5, (string) $data['contact'], 0, 'L', false, 0, '', '', true);
        $pdf->Ln(7);

        foreach (['HBL:' => (string) $booking->house_bl, 'MBL:' => (string) $booking->master_bl, 'Booking:' => (string) $data['booking']] as $label => $value) {
            $pdf->SetFont('Helvetica', '', 18);
            $height = max(5, $pdf->getStringHeight(130, $value));
            $pdf->SetFont('Helvetica', 'B', 18);
            $pdf->MultiCell(40, 5, $label, 0, 'L', false, 0, 10, '', false);
            $pdf->SetFont('Helvetica', '', 18);
            $pdf->MultiCell(130, $height, $value, 0, 'L', false, 1, '', '', true);
            $pdf->Ln(5);
        }

        $name = fn (string $table, string $key, mixed $id) => $id ? (string) DB::table($table)->where($key, $id)->value('nome') : '';

        foreach ([
            'Navio:' => $name('navio', 'navio_id', $booking->navio_id),
            'Armador:' => $name('armador', 'armador_id', $booking->armador_id),
            'Porto de Embarque:' => $data['origin'],
            'Destino:' => $data['destination'],
            'Exportador:' => $data['shipper'],
            'Importador:' => $name('pessoa', 'pessoa_id', $booking->pessoa_id_importador),
        ] as $label => $value) {
            $pdf->SetFont('Helvetica', '', 12);
            $height = max(7, $pdf->getStringHeight(135, (string) $value));
            $pdf->SetFont('Helvetica', 'B', 12);
            $pdf->MultiCell(55, $height, $label, 1, 'C', false, 0, 10, '', true);
            $pdf->SetFont('Helvetica', '', $label === 'Exportador:' ? 11 : 12);
            $pdf->MultiCell(135, $height, (string) $value, 1, 'C', false, 1, '', '', true);
            $pdf->Ln(7);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function billing(TCPDF $pdf, Embarque $booking, array $data): void
    {
        $maritime = $data['maritime'];

        $pdf->AddPage();
        $pdf->SetMargins(7, 5);
        $pdf->SetAutoPageBreak(true, 7);
        $pdf->Image(resource_path('images/logo.png'), 15, 10, 30);

        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->MultiCell(100, 4, 'DMF LOGISTICS DO BRASIL LTDA', 0, 'L', false, 1, 60, 10, true);
        $pdf->Ln(4);
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->MultiCell(100, 4, 'Billing Instructions: '.$data['type'], 0, 'L', false, 1, 60, '', true);
        $pdf->Ln(10);

        $this->pair($pdf, 'DMF Contact:', $data['contact'], 'Updated At:', $data['updated_at']);
        $this->pair($pdf, 'Seller:', $data['seller'], 'Shipment Type:', $data['shipment']);

        $this->field($pdf, 'C/nee:', $data['consignee']);
        $this->field($pdf, 'Notify:', $data['notify']);
        $this->field($pdf, 'Shipper:', $data['shipper']);
        $this->field($pdf, 'Contacts:', $data['contacts']);
        $this->field($pdf, $maritime ? 'Port of Origin:' : 'Airport of Origin:', $data['origin']);
        $this->field($pdf, $maritime ? 'Port of Destination:' : 'Airport of Destination:', $data['destination']);

        if ($maritime) {
            // A capa mostra o armador da reserva, mesmo com coloader.
            $carrier = $booking->armador_id ? (string) DB::table('armador')->where('armador_id', $booking->armador_id)->value('nome') : '';
            $this->row($pdf, [[45, 'SS Line:', 'B'], [50, $carrier, ''], [45, 'Free Time Demurrage:', 'B'], [50, (string) $data['free_time'], '']]);
        } else {
            $this->field($pdf, 'Air Company:', $data['carrier']);
        }

        $this->field($pdf, 'Booking:', $data['booking']);
        $this->field($pdf, 'Type and Quantity:', $this->goods($booking));
        $pdf->Ln(4);
        $this->field($pdf, 'Inland:', $data['inland']);
        $this->field($pdf, 'Icoterm:', $data['incoterm']);
        $this->field($pdf, 'Invoice:', $data['invoice']);
        $this->field($pdf, 'Customer Reference:', $data['customer_ref']);
        $this->field($pdf, 'Obs. Embarque:', $data['notes'], 15);
        $data['export'] && $this->field($pdf, 'Instruções Especiais:', (string) $data['special'], 15);
        $pdf->Ln(4);

        $this->costs($pdf, $booking);
        $this->footnotes($pdf, $data);
    }

    private function costs(TCPDF $pdf, Embarque $booking): void
    {
        $pdf->SetFillColor(245, 245, 245);
        $this->row($pdf, [[100, 'Agreed Costs', 'B'], [25, 'B/R', 'B'], [25, 'S/R', 'B'], [20, 'Billing Type', 'B'], [20, 'Due To', 'B']], align: ['C', 'C', 'C', 'C', 'C'], fill: true);

        foreach ($this->costRows($booking) as $row) {
            $this->row($pdf, [[100, $row['name'], ''], [25, $row['buying'], ''], [25, $row['selling'], ''], [20, $row['billing'], ''], [20, $row['due_to'], '']], align: ['L', 'R', 'R', 'C', 'C']);
        }
    }

    /** Na capa, a despesa só em percentual mostra o percentual, e não há "INCLUSO". @return list<array<string, string>> */
    public function costRows(Embarque $booking): array
    {
        $amount = fn (mixed $rate, mixed $percent, ?string $symbol) => ! (float) $rate && (float) $percent != 0
            ? number_format((float) $percent, 2, ',', '.').' %'
            : trim("{$symbol} ".number_format((float) $rate, 2, ',', '.'));

        return $this->instruction->expenseRows($booking)
            ->map(fn (object $c) => [
                'name' => "{$c->name} / {$c->acronym}"
                    .(filled($c->equipment) ? " ({$c->equipment})" : '')
                    .($c->ref_bl ? " ( BL: {$c->bl_name})" : '')
                    .($c->ref_container && $c->numero ? " ({$c->numero} ({$c->container_bl}))" : ''),
                'buying' => $amount($c->buying_rate, $c->buying_rate_perc, $c->br_symbol),
                'selling' => $amount($c->selling_rate, $c->selling_rate_perc, $c->sr_symbol),
                'billing' => self::BILLING[$c->billing] ?? '',
                'due_to' => (string) $c->due_to,
            ])
            ->all();
    }

    /** Depósito, seguro, os campos em branco de câmbio e total, os despachantes, a demurrage e o endereço. */
    private function footnotes(TCPDF $pdf, array $data): void
    {
        $label = function (int $width, string $text, string $style = 'B', int $border = 0, int|string $x = '', string $align = 'L') use ($pdf): void {
            $pdf->SetFont('Helvetica', $style, 8);
            $pdf->MultiCell($width, 4, $text, $border, $align, false, 0, $x, '', true);
        };

        $pdf->Ln(4);
        $label(50, 'Security Deposit', 'B', 1);
        $label(20, $data['deposit'], '', 1, '', 'C');
        $label(50, 'Currency Rate', 'B', 0, 100, 'C');
        $label(47, 'Fee', 'B', 0, '', 'C');
        $pdf->Ln(4);
        $label(50, 'USD', '', 1, 100);
        $label(47, 'R$', '', 1);
        $pdf->Ln(4);
        $label(50, 'Insurance', 'B', 1);
        $label(20, $data['insurance'], '', 1, '', 'C');
        $label(50, 'R$', '', 1, 100);
        $pdf->Ln(8);
        $label(50, 'TOTAL', 'B', 0, 100, 'C');
        $pdf->Ln(4);
        $label(50, 'R$', '', 1, 100);
        $pdf->Ln(8);

        foreach (['DMF Broker' => $data['dmf_broker'], 'Customer Broker' => $data['client_broker'], 'Customer Broker Email' => $data['client_broker_email']] as $title => $value) {
            $this->row($pdf, [[50, $title, 'B'], [140, (string) $value, '']], border: 0);
        }

        foreach ($data['broker_contacts'] as $contact) {
            $this->row($pdf, [[50, '', ''], [140, $contact, '']], border: 0);
        }

        $pdf->Ln(8);
        $label(50, 'Demurrage:');
        $pdf->Ln(4);
        $label(10, 'NO', 'B', 1);
        $label(10, ' ', '', 1);
        $label(10, 'DAYS', 'B', 1, 30);
        $label(10, ' ', '', 1);

        $pdf->SetAutoPageBreak(false);
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->MultiCell(190, 5, "Rua Borges de Medeiros, 274 - 2o. Andar\nSanta Cruz do Sul - RS - Brasil CEP: 96810-130\nPhone: +55 51 3717-8200 / FAX +55 51 3717-8224", 0, 'C', false, 1, 10, 272, true);
        $pdf->SetAutoPageBreak(true, 7);
    }

    private function pair(TCPDF $pdf, string $left, string $leftValue, string $right, string $rightValue): void
    {
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(45, 4, $left, 0, 'L', false, 0, '', '', true);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(47, 4, $leftValue, 1, 'C', false, 0, '', '', true);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->MultiCell(40, 4, $right, 0, 'L', false, 0, 110, '', true);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->MultiCell(47, 4, $rightValue, 1, 'C', false, 1, '', '', true);
        $pdf->Ln(4);
    }

    private function field(TCPDF $pdf, string $label, ?string $value, int $minimum = 4): void
    {
        $this->row($pdf, [[45, $label, 'B'], [145, (string) $value, '']], $minimum);
    }

    /** Uma linha de células com a altura do texto mais alto. @param  list<array{0: int, 1: string, 2: string}>  $cells [largura, texto, estilo] */
    private function row(TCPDF $pdf, array $cells, int $minimum = 4, int $border = 1, array $align = [], bool $fill = false): void
    {
        $height = $minimum;

        foreach ($cells as [$width, $text, $style]) {
            $pdf->SetFont('Helvetica', $style, 8);
            $height = max($height, $pdf->getStringHeight($width, $text));
        }

        if ($pdf->GetY() + $height > $pdf->getPageHeight() - 7) {
            $pdf->AddPage();
        }

        foreach ($cells as $i => [$width, $text, $style]) {
            $pdf->SetFont('Helvetica', $style, 8);
            $pdf->MultiCell($width, $height, $text, $border, $align[$i] ?? 'L', $fill, $i === count($cells) - 1 ? 1 : 0, '', '', true);
        }
    }

    private function goods(Embarque $booking): string
    {
        return DB::table('mercadoria as m')->leftJoin('tipo_container as t', 't.tipo_container_id', '=', 'm.tipo_container_id')
            ->where('m.embarque_id', $booking->getKey())->orderBy('m.nome')
            ->get(['m.quantidade', 't.nome as equipment'])
            ->map(fn (object $good) => "{$good->quantidade} x {$good->equipment}")
            ->implode('  |  ');
    }
}
