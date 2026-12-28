<?php

namespace App\Actions\AgentDirectory;

use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TCPDF;

/**
 * agente/gerarPdfAgente (legado): os dados do agente em inglês, os países e os contatos autorizados. Mesmas posições do
 * legado; os títulos saem em Helvetica negrito (o legado usa BebasNeue).
 */
class AgentPdf
{
    public function __invoke(Pessoa $agent): StreamedResponse
    {
        $pdf = $this->render($agent);

        return response()->streamDownload(fn () => print ($pdf->Output('', 'S')), "agente-{$agent->getKey()}.pdf", ['Content-Type' => 'application/pdf']);
    }

    public function render(Pessoa $agent): TCPDF
    {
        $pdf = new class('P', 'mm', 'A4', true) extends TCPDF
        {
            public function Footer(): void
            {
                $this->SetFont('helvetica', 'B', 8);
                $this->Cell(70, 10, '', 0, false, 'L', false, '', 0, false, 'T', 'M');
                $this->Cell(50, 10, '© '.date('Y').' DMF Logistics do Brasil LTDA (www.dmflog.com.br)', 0, false, 'C');
                $this->Cell(0, 10, 'Página '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, false, 'R', false, '', 0, false, 'T', 'M');
            }
        };
        $pdf->SetCreator('DMF Logistics');
        $pdf->SetAuthor('DMF Logistics');
        $pdf->SetTitle('DMF Logistics');
        $pdf->setPrintHeader(false);
        $pdf->SetFooterMargin(10);
        $pdf->AddPage();
        $pdf->SetMargins(10, 10, 10);

        $pdf->Image(resource_path('images/logo_head_1.png'), 10, 5, 30);
        $pdf->SetDrawColor(165, 29, 33);
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->MultiCell(190, 5, 'Details', 'B', 'L', false, 1, 10, 25, true);

        $pdf->SetFont('Helvetica', 'B', 10);
        foreach ([['Name:', 10, 35], ['Corporate Name:', 10, 45], ['Phone:', 10, 65], ['Fax:', 10, 75], ['Site:', 10, 85], ['Country:', 10, 95], ['Address:', 100, 45], ['CNPJ-NIF:', 100, 65], ['Network:', 100, 75], ['Registration date:', 100, 85]] as [$label, $x, $y]) {
            $pdf->MultiCell(95, 25, $label, '', 'L', false, 1, $x, $y, true);
        }

        $pdf->SetFont('Helvetica', '', 10);
        $pdf->MultiCell(170, 25, (string) $agent->nome, '', 'L', false, 1, 22, 35, true);
        $pdf->MultiCell(95, 25, (string) $agent->razao_social, '', 'L', false, 1, 10, 50, true);
        $pdf->MultiCell(75, 25, (string) $agent->fone1, '', 'L', false, 1, 24, 65, true);
        $pdf->MultiCell(75, 25, (string) $agent->fax, '', 'L', false, 1, 20, 75, true);
        $pdf->MultiCell(75, 25, (string) $agent->url, '', 'L', false, 1, 20, 85, true);
        $pdf->MultiCell(95, 25, (string) $agent->endereco, '', 'L', false, 1, 100, 50, true);
        $pdf->MultiCell(90, 25, (string) $agent->cnpj, '', 'L', false, 1, 118, 65, true);
        $pdf->MultiCell(90, 25, (string) DB::table('network')->where('network_id', $agent->network_id)->value('nome'), '', 'L', false, 1, 116, 75, true);
        $pdf->MultiCell(95, 5, $agent->dteCadastro ? date('d-m-Y', strtotime($agent->dteCadastro)) : '', '', 'L', false, 1, 132, 85, true);

        $pdf->Ln();
        $countries = $agent->agentCountries()->with('country')->get();

        if ($countries->isEmpty()) {
            $pdf->MultiCell(95, 5, 'Is not associated with any country', '', 'L', false, 1, 27, 95, true);
        }

        $y = 95;
        foreach ($countries as $row) {
            $pdf->MultiCell(95, 5, (string) $row->country?->nome, '', 'L', false, 1, 27, $y, true);
            $y = $pdf->GetY();
        }

        $pdf->Ln();
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->MultiCell(190, 5, 'Contacts', 'B', 'L', false, 1, 10, '', true);
        $pdf->Ln(2);
        $y = $pdf->GetY();

        $pdf->SetFont('Helvetica', '', 10);
        $contacts = $agent->agentContacts()->where('autorizado', '1')->get();

        if ($contacts->isEmpty()) {
            $pdf->MultiCell(95, 5, 'No contacts registered', '', 'L', false, 1, 10, $y, true);

            return $pdf;
        }

        $pdf->MultiCell(80, 5, 'Name', 'TBL', 'L', false, 1, 10, $y, true);
        $pdf->MultiCell(80, 5, 'Email', 'TBL', 'L', false, 1, 90, $y, true);
        $pdf->MultiCell(0, 5, 'Phone', 'TBLR', 'L', false, 1, 170, $y, true);
        $y = $pdf->GetY();

        foreach ($contacts as $contact) {
            $pdf->MultiCell(80, 5, (string) $contact->name, 'B', 'L', false, 1, 10, $y, true);
            $pdf->MultiCell(80, 5, (string) $contact->email, 'B', 'L', false, 1, 90, $y, true);
            $pdf->MultiCell(0, 5, (string) $contact->telefone, 'B', 'L', false, 1, 170, $y, true);
            $pdf->Ln(1);
            $y = $pdf->GetY();
        }

        return $pdf;
    }
}
