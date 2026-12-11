<?php

namespace Tests\Feature\Actions\Cobranca\Nfse;

use App\Actions\Cobranca\Nfse\IssueNfse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class IssueBeforeSettlementTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    /** podeEmitirNfseSemBaixa: com o boleto Sicredi emitido (inclusive parcela) a IC aberta emite a NFS-e antes da baixa. */
    public function test_an_open_charge_with_an_issued_sicredi_boleto_can_issue_before_settlement(): void
    {
        $charge = $this->charge();
        $this->assertFalse(IssueNfse::canIssueBeforeSettlement($charge));

        foreach ([['status' => 'erro', 'linha_digitavel' => '1'], ['status' => 'emitido', 'linha_digitavel' => null], ['status' => 'emitido', 'linha_digitavel' => '']] as $i => $row) {
            DB::table('fin_charges_boleto_sicredi')->insert(['ref_charge' => $charge->id, 'seu_numero' => "A{$i}", 'valor' => 10, 'data_vencimento' => '2026-12-20', ...$row]);
        }
        $this->assertFalse(IssueNfse::canIssueBeforeSettlement($charge));

        DB::table('fin_charges_boleto_sicredi')->insert(['ref_charge' => $charge->id, 'seu_numero' => 'B1', 'valor' => 10, 'data_vencimento' => '2026-12-20', 'status' => 'emitido', 'linha_digitavel' => '74891', 'parcela_indice' => 1]);
        $this->assertTrue(IssueNfse::canIssueBeforeSettlement($charge));
    }

    /** clienteTemPrazoNegociado: prazo do cadastro atual (IMPO/EXPO ou geral) > 0 libera a NFS-e na IC aberta; zero ou sem cadastro, não. */
    public function test_an_open_charge_of_a_client_with_a_negotiated_term_can_issue_before_settlement(): void
    {
        $charge = $this->charge([], ['cliente_id' => 20, 'impor_expor' => 'e']);
        $this->assertFalse(IssueNfse::canIssueBeforeSettlement($charge));

        DB::table('fin_clients_boleto')->insert(['ref_client' => 20, 'prazo' => '0', 'prazo_exp' => '0']);
        $this->assertFalse(IssueNfse::canIssueBeforeSettlement($charge));

        DB::table('fin_clients_boleto')->where('ref_client', 20)->update(['prazo_exp' => '15']);
        $this->assertTrue(IssueNfse::canIssueBeforeSettlement($charge));
    }
}
