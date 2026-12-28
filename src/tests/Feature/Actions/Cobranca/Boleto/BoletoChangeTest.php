<?php

namespace Tests\Feature\Actions\Cobranca\Boleto;

use App\Actions\Cobranca\Boleto\ChangeBoleto;
use App\Actions\Cobranca\Boleto\IssueBoleto;
use App\Actions\Cobranca\Boleto\UpdateBoletosAfterRecalculation;
use App\Actions\Cobranca\Recalculation\AfterRecalculation;
use App\Actions\Cobranca\Recalculation\RecalculateCharge;
use App\Models\FinCharges;
use App\Models\FinChargesBoletoSicredi;
use DomainException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsBoletos;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BoletoChangeTest extends TestCase
{
    use BuildsBoletos, BuildsCharges, LegacySchema;

    private FinCharges $charge;

    private FinChargesBoletoSicredi $boleto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sicredi();
        $this->mock(AfterRecalculation::class)->shouldReceive('__invoke')->byDefault();
        $this->charge = $this->boletoCharge();
        $this->boleto = app(IssueBoleto::class)($this->charge, 1, today()->addDays(3)->toDateString())['boleto'];
    }

    private function change(array $data): array
    {
        return app(ChangeBoleto::class)($this->boleto->fresh(), $data + ['data_vencimento' => $this->boleto->data_vencimento->toDateString(), 'valor' => 995, 'desconto' => 0, 'data_desconto' => null], 1);
    }

    public function test_due_date_and_discount_are_changed_on_the_title_itself(): void
    {
        $due = today()->addDays(10)->toDateString();
        $until = today()->addDays(5)->toDateString();

        $result = $this->change(['data_vencimento' => $due, 'desconto' => 20, 'data_desconto' => $until]);

        $this->assertFalse($result['warning']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/211001234/data-vencimento') && $r['dataVencimento'] === $due);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/211001234/desconto') && $r['valorDesconto1'] == 20);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/211001234/data-desconto') && $r['data1'] === $until);

        $boleto = $this->boleto->fresh();
        $this->assertSame([$due, 20.0, $until], [$boleto->data_vencimento->toDateString(), $boleto->desconto_valor, $boleto->desconto_data->toDateString()]);
        $this->assertStringContainsString('Alteração Sicredi (nosso número 211001234)', DB::table('fin_charges_log')->orderByDesc('id')->value('historico'));
        $this->assertSame(1, FinChargesBoletoSicredi::count());
    }

    public function test_a_different_value_cancels_the_title_and_issues_another_one_with_the_discount(): void
    {
        $this->change(['valor' => 1200, 'data_vencimento' => today()->addDays(8)->toDateString(), 'desconto' => 30, 'data_desconto' => today()->addDays(4)->toDateString()]);

        $this->assertSame('baixado', $this->boleto->fresh()->status);
        $new = FinChargesBoletoSicredi::issuedFor($this->charge->id);
        $this->assertSame(['211001235', 1200.0, 30.0, 'R000000102'], [$new->nosso_numero, $new->valor, $new->desconto_valor, $new->seu_numero]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['valor'] ?? null) == 1200 && ($r['valorDesconto1'] ?? null) == 30 && $r['tipoDesconto'] === 'VALOR');
    }

    #[DataProvider('invalid')]
    public function test_invalid_changes_are_refused_before_calling_sicredi(array $data, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        try {
            $this->change($data);
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && ! str_ends_with($r->url(), '/baixa'));
        }
    }

    public static function invalid(): array
    {
        return [
            'due today' => [['data_vencimento' => today()->toDateString()], 'posterior ao dia atual'],
            'discount equal to the value' => [['desconto' => 995, 'data_desconto' => today()->addDay()->toDateString()], 'menor que o valor'],
            'discount without date' => [['desconto' => 10], 'até quando o desconto vale'],
            'discount date after the due date' => [['desconto' => 10, 'data_desconto' => today()->addDays(30)->toDateString()], 'entre hoje e o vencimento'],
            'nothing changed' => [[], 'Nenhum dado foi alterado'],
        ];
    }

    public function test_recalculation_update_keeps_the_boleto_when_nothing_changed_and_replaces_it_when_the_value_changed(): void
    {
        $this->assertTrue(app(UpdateBoletosAfterRecalculation::class)($this->charge, 1)['skipped']);

        $this->charge->forceFill(['total_value' => 1500])->save();
        $due = today()->addDays(9)->toDateString();
        $result = app(UpdateBoletosAfterRecalculation::class)($this->charge, 1, $due);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('Boleto atualizado para R$ 1.495,00, vencimento', $result['message']);
        $this->assertSame([1495.0, $due], [FinChargesBoletoSicredi::issuedFor($this->charge->id)->valor, FinChargesBoletoSicredi::issuedFor($this->charge->id)->data_vencimento->toDateString()]);
    }

    public function test_a_past_due_date_is_not_applied_and_the_discount_that_no_longer_fits_is_dropped(): void
    {
        $this->change(['desconto' => 20, 'data_desconto' => today()->addDays(2)->toDateString()]);
        $this->charge->forceFill(['total_value' => 1500])->save();

        $result = app(UpdateBoletosAfterRecalculation::class)($this->charge, 1, today()->toDateString());
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('A data precisa ser posterior a hoje', $result['message']);

        $result = app(UpdateBoletosAfterRecalculation::class)($this->charge, 1, today()->addDay()->toDateString());
        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('O desconto anterior não coube no novo valor e foi retirado.', $result['message']);
        $this->assertNull(FinChargesBoletoSicredi::issuedFor($this->charge->id)->desconto_valor);
    }

    public function test_recalculating_with_the_update_option_adjusts_the_boleto_and_reports_the_result(): void
    {
        $this->item($this->charge, 1300, expense: 500, stale: 1300);
        $recalculate = app(RecalculateCharge::class);

        $recalculate($this->charge, RecalculateCharge::SINGLE, true, false, $this->user(), [], ['due' => today()->addDays(6)->toDateString()]);

        $this->assertSame(['failed' => false, 'message' => 'Boleto atualizado para R$ 1.295,00, vencimento '.today()->addDays(6)->format('d/m/Y').'.'], $recalculate->boletoNotice());
        $this->assertSame(1295.0, FinChargesBoletoSicredi::issuedFor($this->charge->id)->valor);

        $recalculate($this->charge->fresh(), RecalculateCharge::SINGLE, true, false, $this->user(), [], ['due' => today()->toDateString()]);
        $this->assertSame(['failed' => true, 'message' => 'Boleto não atualizado. A data de vencimento deve ser posterior ao dia atual.'], $recalculate->boletoNotice());
    }

    public function test_recalculating_a_settled_charge_reissues_the_liquidated_boleto_with_the_new_value(): void
    {
        $this->boleto->update(['status' => 'liquidado']);
        $this->charge->forceFill(['status' => 2])->save();
        $this->item($this->charge, 1300, expense: 500, stale: 1300);
        $due = today()->addDays(6)->toDateString();
        $recalculate = app(RecalculateCharge::class);

        $recalculate($this->charge, RecalculateCharge::SINGLE, true, false, $this->user('manager'), [], ['due' => $due], 'Valor da taxa corrigido');

        $this->assertSame(0, $this->charge->fresh()->status->value);
        $this->assertSame('liquidado', $this->boleto->fresh()->status);
        $new = FinChargesBoletoSicredi::issuedFor($this->charge->id);
        // a taxa de boleto da baixa foi zerada com a reabertura: 1.300 − 10 de desconto
        $this->assertSame(['211001235', 1290.0, $due], [$new->nosso_numero, $new->valor, $new->data_vencimento->toDateString()]);
        $this->assertNotSame($this->boleto->seu_numero, $new->seu_numero);
        $this->assertSame(['failed' => false, 'message' => 'Boleto liquidado reemitido com o valor recalculado (nosso número 211001235), vencimento '.today()->addDays(6)->format('d/m/Y').'.'], $recalculate->boletoNotice());
    }

    public function test_reissued_installments_are_reported_in_the_feminine(): void
    {
        DB::table('fin_clients_boleto')->update(['boletos_parcelas' => json_encode(['i' => [['prazo' => 30, 'percentual' => 50], ['prazo' => 60, 'percentual' => 50]], 'e' => []])]);
        $this->boleto->update(['status' => 'liquidado', 'parcela_indice' => 1]);

        $result = app(UpdateBoletosAfterRecalculation::class)($this->charge, 1, today()->addDays(6)->toDateString());

        $this->assertStringContainsString('Parcela 1 reemitida com o valor recalculado', $result['message']);
    }

    public function test_recalculating_a_settled_charge_with_a_sicredi_boleto_needs_a_future_due_date(): void
    {
        $this->boleto->update(['status' => 'liquidado']);
        $this->charge->forceFill(['status' => 1])->save();

        foreach ([null, ['due' => null], ['due' => today()->toDateString()]] as $boleto) {
            try {
                app(RecalculateCharge::class)($this->charge, RecalculateCharge::SINGLE, true, false, $this->user('manager'), [], $boleto, 'motivo');
                $this->fail('Esperava DomainException.');
            } catch (DomainException $e) {
                $this->assertSame($boleto === null ? 'Informe o vencimento para reemitir o boleto.' : 'A data de vencimento do boleto deve ser posterior ao dia atual.', $e->getMessage());
            }
        }

        $this->assertSame(1, $this->charge->fresh()->status->value);
    }

    public function test_merging_cancels_the_boletos_of_the_charges_that_go_away_and_issues_one_for_the_survivor(): void
    {
        // a IC mais antiga (a do setUp) perde o boleto e recebe as outras; o boleto da IC apagada é baixado
        $this->boleto->update(['status' => 'baixado']);
        $other = $this->charge(['total_value' => 800]);
        $otherBoleto = app(IssueBoleto::class)($other, 1, today()->addDays(3)->toDateString())['boleto'];
        $this->item($this->charge, 400, stale: 400);
        $this->item($other, 400, expense: 501, stale: 400);

        $recalculate = app(RecalculateCharge::class);
        $target = $recalculate($this->charge, RecalculateCharge::MERGE, false, false, $this->user(), [], ['due' => today()->addDays(5)->toDateString()]);

        $this->assertTrue($target->is($this->charge));
        $this->assertNull(FinCharges::find($other->id));
        $this->assertSame('baixado', $otherBoleto->fresh()->status);
        $new = FinChargesBoletoSicredi::issuedFor($this->charge->id);
        $this->assertSame(['211001236', 795.0], [$new->nosso_numero, $new->valor]);
        $this->assertSame(['failed' => false, 'message' => 'Boleto gerado com o valor recalculado.'], $recalculate->boletoNotice());
    }

    public function test_a_charge_whose_boleto_cannot_be_cancelled_is_not_merged(): void
    {
        $other = $this->charge(['total_value' => 800]);
        app(IssueBoleto::class)($other, 1, today()->addDays(3)->toDateString());
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            'sicredi.test/sb/auth/*' => Http::response(['access_token' => 'jwt', 'expires_in' => 300]),
            'sicredi.test/sb/cobranca/boleto/v1/boletos/*/baixa' => Http::response(['mensagem' => 'Título bloqueado'], 422),
        ]);
        $this->item($this->charge, 400, stale: 400);
        $this->item($other, 400, expense: 501, stale: 400);

        $recalculate = app(RecalculateCharge::class);
        $recalculate($this->charge, RecalculateCharge::MERGE, false, false, $this->user(), [], ['due' => null]);

        $this->assertNotNull(FinCharges::find($other->id));
        $this->assertTrue($recalculate->boletoNotice()['failed']);
        $this->assertStringContainsString("Não foi possível baixar o boleto da cobrança {$other->id}: Título bloqueado", $recalculate->boletoNotice()['message']);
    }
}
