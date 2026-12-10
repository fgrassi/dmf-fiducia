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
}
