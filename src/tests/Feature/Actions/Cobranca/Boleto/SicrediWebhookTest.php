<?php

namespace Tests\Feature\Actions\Cobranca\Boleto;

use App\Actions\Cobranca\Boleto\IssueBoleto;
use App\Actions\Cobranca\Nfse\IssueNfse;
use App\Models\FinCharges;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsBoletos;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SicrediWebhookTest extends TestCase
{
    use BuildsBoletos, BuildsCharges, LegacySchema;

    private FinCharges $charge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sicredi();
        $this->charge = $this->boletoCharge();
        app(IssueBoleto::class)($this->charge, 1);
        // sem NFS-e na baixa: a regra do cliente bloqueia a emissão
        DB::table('fin_clients_nfse_regra')->insert(['ref_client' => 20, 'impor_expor' => 'i', 'tomador' => 'cliente', 'justificativa' => 'x', 'bloquear_emissao' => 1]);
    }

    private function event(array $payload = [], string $query = '?token=segredo'): TestResponse
    {
        return $this->postJson("/api/sicredi/webhook{$query}", $payload + [
            'idEventoWebhook' => 'evt-1', 'nossoNumero' => '211001234', 'movimento' => 'LIQUIDACAO_PIX',
            'valorLiquidacao' => '1010,50', 'valorJuros' => 15.5, 'dataEvento' => [2026, 11, 25, 10, 0],
        ]);
    }

    public function test_liquidation_settles_the_open_charge_once(): void
    {
        $this->event()->assertOk()->assertJson(['outcome' => 'baixado', 'duplicado' => false, 'ref_charge' => $this->charge->id]);
        $this->event()->assertOk()->assertJson(['outcome' => 'duplicado', 'duplicado' => true]);

        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 2, 'received_value' => 1010.5, 'interest' => 15.5, 'discount' => 10, 'payment_confirmation' => '2026-11-25']);
        $this->assertDatabaseHas('fin_charges_boleto_sicredi', ['status' => 'liquidado']);
        $this->assertSame(1, DB::table('fin_payment_boleto')->where('ref_charge', $this->charge->id)->count());
        $this->assertSame(1, DB::table('fin_charges_log')->where('acao', 'baixa_boleto')->count());
        $this->assertCount(1, $this->sentSubjects());
    }

    public function test_installments_settle_the_charge_only_when_all_are_paid(): void
    {
        DB::table('fin_charges_boleto_sicredi')->update(['status' => 'baixado']);
        $this->charge->forceFill(['created_at' => today()])->save();
        DB::table('fin_clients_boleto')->update(['boletos_parcelas' => json_encode(['i' => [['prazo' => 7, 'percentual' => 50], ['prazo' => 14, 'percentual' => 50]], 'e' => []])]);
        app(IssueBoleto::class)->all($this->charge->fresh(), 1);

        $this->event(['idEventoWebhook' => 'evt-1', 'nossoNumero' => '211001235', 'valorLiquidacao' => '497,50', 'valorJuros' => 1.5])
            ->assertOk()->assertJson(['outcome' => 'liquidado', 'mensagem' => 'Parcela liquidada. Cobrança permanece em aberto até os demais boletos.']);
        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 0]);
        $this->assertDatabaseHas('fin_charges_boleto_sicredi', ['nosso_numero' => '211001235', 'status' => 'liquidado', 'valor_liquidacao' => 497.5, 'valor_juros' => 1.5]);
        $this->assertStringStartsWith('2026-11-25', DB::table('fin_charges_boleto_sicredi')->where('nosso_numero', '211001235')->value('data_liquidacao'));

        $this->event(['idEventoWebhook' => 'evt-2', 'nossoNumero' => '211001236', 'valorLiquidacao' => '500,00', 'valorJuros' => 2, 'dataEvento' => [2026, 11, 27, 10, 0]])
            ->assertOk()->assertJson(['outcome' => 'baixado', 'mensagem' => 'Todas as parcelas liquidadas e cobrança baixada por boleto.']);
        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 2, 'received_value' => 997.5, 'interest' => 3.5, 'payment_confirmation' => '2026-11-27']);
        $this->assertSame(1, DB::table('fin_charges_log')->where('acao', 'baixa_boleto')->count());
    }

    public function test_the_nfse_of_a_boleto_client_is_issued_on_the_settlement(): void
    {
        // o bloqueio é da regra de exportação; a reserva é de importação
        DB::table('fin_clients_nfse_regra')->update(['impor_expor' => 'e']);
        $this->mock(IssueNfse::class)->shouldReceive('withInstruction')->once()->withArgs(fn ($charge, $user, $sendEmail) => $charge->is($this->charge) && $sendEmail)->andReturnNull();

        $this->event()->assertOk()->assertJson(['outcome' => 'baixado']);
    }

    public function test_reversal_is_recorded_without_reopening_the_charge(): void
    {
        $this->event();

        $this->event(['idEventoWebhook' => 'evt-2', 'movimento' => 'ESTORNO_LIQUIDACAO_REDE'])->assertOk()->assertJson(['outcome' => 'estornado']);

        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 2]);
        $this->assertDatabaseHas('fin_charges_boleto_sicredi', ['status' => 'estornado']);
    }

    public function test_unknown_boleto_is_acknowledged_and_ignored(): void
    {
        $this->event(['nossoNumero' => '999'])->assertOk()->assertJson(['outcome' => 'not_found']);

        $this->assertDatabaseHas('fin_sicredi_webhook_evento', ['status_processamento' => 'ignorado']);
        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 0]);
    }

    #[TestWith(['', 401])]
    #[TestWith(['?token=errado', 401])]
    public function test_refuses_calls_without_the_secret(string $query, int $status): void
    {
        $this->event(query: $query)->assertStatus($status);

        $this->assertDatabaseHas('fin_charges', ['id' => $this->charge->id, 'status' => 0]);
    }

    public function test_refuses_everything_while_no_secret_is_configured(): void
    {
        config(['services.sicredi.webhook_token' => '']);

        $this->event(query: '?token=')->assertStatus(503);

        $this->assertDatabaseCount('fin_sicredi_webhook_evento', 0);
    }

    public function test_incomplete_payload_is_rejected(): void
    {
        $this->event(['movimento' => ''])->assertStatus(422);
    }
}
