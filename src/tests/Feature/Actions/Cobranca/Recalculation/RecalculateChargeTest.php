<?php

namespace Tests\Feature\Actions\Cobranca\Recalculation;

use App\Actions\Cobranca\Recalculation\AfterRecalculation;
use App\Actions\Cobranca\Recalculation\RecalculateCharge;
use App\Models\FinCharges;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class RecalculateChargeTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-27 10:00');
        $this->usdRate();
        $this->after = $this->mock(AfterRecalculation::class);
        $this->after->shouldReceive('__invoke')->byDefault();
    }

    private $after;

    private function recalculate(FinCharges $charge, string $mode = RecalculateCharge::SINGLE, bool $withoutIof = false, bool $keepIof = false)
    {
        return app(RecalculateCharge::class)($charge, $mode, $withoutIof, $keepIof, $this->user());
    }

    /** USD 100 (cotação 5,1 = 510) + BRL 200; IOF de 3,5% só sobre o item em moeda estrangeira. */
    private function chargeWithItems(array $attributes = []): FinCharges
    {
        $charge = $this->charge($attributes);
        $this->item($charge, 100, currency: 2);
        $this->item($charge, 200, currency: 1, expense: 501);

        return $charge;
    }

    public function test_discount_expenses_stay_negative(): void
    {
        $charge = $this->charge();
        $this->item($charge, 80, expense: 892);
        $this->item($charge, 200, expense: 501);

        $this->recalculate($charge);

        $this->assertSame([-80.0, 200.0], $this->itemValues($charge));
    }

    public function test_nfse_in_progress_is_refused(): void
    {
        $processing = $this->charge(booking: ['embarque_id' => 11]);
        $this->item($processing, 100);
        DB::table('fin_charges_nfse')->insert(['ref_charge' => $processing->id, 'id_externo' => 'x', 'status' => 'processando']);
        $this->assertRefused($processing, 'Não é possível recalcular enquanto houver NFS-e em processamento. Aguarde a finalização e tente novamente.');
    }

    public function test_recalculation_waits_while_an_expense_of_the_charge_has_its_edit_released(): void
    {
        $charge = $this->chargeWithItems();
        DB::table('fin_expenses_values')->where('ref_expense', 500)->update(['edicao_liberada' => 1]);

        $this->assertRefused($charge, 'Não é possível recalcular enquanto houver despesa com edição liberada. Aguarde o Comercial salvar o ajuste.');
        $this->assertSame([1.0, 1.0], $this->itemValues($charge));

        DB::table('fin_expenses_values')->update(['edicao_liberada' => 0]);
        $this->recalculate($charge);

        $this->assertSame([510.0, 200.0], $this->itemValues($charge));
    }

    public function test_outdated_rate_refuses_and_warns_finance_without_touching_the_items(): void
    {
        $charge = $this->chargeWithItems();
        DB::table('fin_currencies_rates_values')->delete();

        $this->assertRefused($charge, 'Não foi possível atualizar a cobrança. Taxas desatualizadas.');

        $this->assertSame([1.0, 1.0], $this->itemValues($charge));
        $this->assertContains('DMF Logistics: AVISO: Cotacao padrão desatualizada para a moeda USD', $this->sentSubjects()->all());
    }

    public function test_all_mode_skips_pdf_email_and_nfse_for_a_charge_with_outdated_rates(): void
    {
        $outdated = $this->charge();
        $this->item($outdated, 100, currency: 2);
        $brl = $this->charge();
        $this->item($brl, 200, currency: 1, expense: 501);
        DB::table('fin_currencies_rates_values')->delete();

        $notified = [];
        $this->after->shouldReceive('__invoke')->andReturnUsing(function (FinCharges $c) use (&$notified) {
            $notified[] = $c->id;
        });
        $this->recalculate($outdated, RecalculateCharge::ALL);

        $this->assertSame([1.0], $this->itemValues($outdated));
        $this->assertSame([$brl->id], $notified);
    }

    public function test_after_recalculation_runs_for_each_recalculated_charge_with_the_nfse_reason(): void
    {
        $charge = $this->chargeWithItems();

        $this->after->shouldReceive('__invoke')->once()->withArgs(fn (FinCharges $c, $userId, $reason, $justification) => $c->is($charge) && $reason === '01' && $justification === 'preço errado');
        app(RecalculateCharge::class)($charge, RecalculateCharge::SINGLE, false, false, $this->user(), ['reason' => '1', 'justification' => 'preço errado']);

        $this->assertStringContainsString('Motivo subst. NFS-e: 01', DB::table('fin_charges_log')->value('historico'));
    }

    public function test_a_settled_charge_is_refused_for_other_profiles_other_modes_and_without_justification(): void
    {
        $charge = $this->chargeWithItems(['status' => 1]);

        foreach ([
            ['financial', RecalculateCharge::SINGLE, 'motivo', 'Somente gerente financeiro, supervisor financeiro ou admin podem recalcular cobrança baixada.'],
            ['manager', RecalculateCharge::ALL, 'motivo', 'Cobrança baixada só pode ser recalculada individualmente.'],
            ['manager', RecalculateCharge::MERGE, 'motivo', 'Cobrança baixada só pode ser recalculada individualmente.'],
            ['manager', RecalculateCharge::SINGLE, '  ', 'Informe a justificativa para recalcular a cobrança baixada.'],
        ] as [$credential, $mode, $justification, $message]) {
            try {
                app(RecalculateCharge::class)($charge, $mode, false, false, $this->user($credential), justification: $justification);
                $this->fail('Esperava DomainException.');
            } catch (DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame(1, $charge->refresh()->status->value);
        $this->assertSame([1.0, 1.0], $this->itemValues($charge));
    }

    private function assertRefused(FinCharges $charge, string $message): void
    {
        try {
            $this->recalculate($charge);
            $this->fail('Esperava DomainException.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
