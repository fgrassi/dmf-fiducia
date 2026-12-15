<?php

namespace Tests\Feature\Actions\NfseRules;

use App\Actions\NfseRules\SaveNfseRule;
use App\Models\FinClientsNfseRegra;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SaveNfseRuleTest extends TestCase
{
    use LegacySchema;

    public function test_creates_the_rule_of_a_client_without_one(): void
    {
        $rule = app(SaveNfseRule::class)($this->data(['separar_nf_grupo_despesas' => true, 'expense_rules' => [7]]), 5);

        $saved = FinClientsNfseRegra::sole();
        $this->assertSame($rule->getKey(), $saved->getKey());
        $this->assertSame([100, 'cliente', 5, 5], [$saved->ref_client, $saved->tomador, $saved->created_by, $saved->updated_by]);
        $this->assertSame([7], DB::table('fin_clients_nfse_regra_despesa')->pluck('regra_despesa_cobranca_id')->all());
    }

    public function test_saving_again_for_the_same_client_updates_the_rule(): void
    {
        app(SaveNfseRule::class)($this->data(['separar_nf_grupo_despesas' => true, 'expense_rules' => [7]]), 5);
        app(SaveNfseRule::class)($this->data(['justificativa' => 'nova justificativa']), 6);

        $saved = FinClientsNfseRegra::sole();
        $this->assertSame(['nova justificativa', 5, 6], [$saved->justificativa, $saved->created_by, $saved->updated_by]);
        $this->assertSame(0, DB::table('fin_clients_nfse_regra_despesa')->count());
    }

    public function test_the_same_client_has_one_rule_per_operation(): void
    {
        app(SaveNfseRule::class)($this->data(['tomador' => 'bl']), 5);
        app(SaveNfseRule::class)($this->data(['impor_expor' => 'e']), 5);

        $this->assertSame(['i' => 'bl', 'e' => 'cliente'], FinClientsNfseRegra::pluck('tomador', 'impor_expor')->all());
    }

    public function test_a_group_rule_leaves_the_client_empty_and_is_unique_per_operation(): void
    {
        app(SaveNfseRule::class)(['grupo_empresa_id' => 9, 'impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'grupo'], 5);
        app(SaveNfseRule::class)(['grupo_empresa_id' => 9, 'impor_expor' => 'i', 'tomador' => 'cliente', 'justificativa' => 'grupo'], 6);

        $saved = FinClientsNfseRegra::sole();
        $this->assertSame([null, 9, 'cliente'], [$saved->ref_client, $saved->grupo_empresa_id, $saved->tomador]);
        $this->assertTrue($saved->isGroupRule());
    }

    public function test_the_client_rule_prevails_over_the_group_rule_and_the_group_one_applies_without_it(): void
    {
        DB::table('grupo_empresa_membro')->insert(['grupo_empresa_id' => 9, 'pessoa_id' => 100, 'created_by' => 1]);
        app(SaveNfseRule::class)(['grupo_empresa_id' => 9, 'impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'grupo'], 5);

        $this->assertSame('bl', FinClientsNfseRegra::applicableTo(100, 'i')->tomador);
        $this->assertNull(FinClientsNfseRegra::applicableTo(100, 'e'));
        $this->assertNull(FinClientsNfseRegra::applicableTo(101, 'i'));

        app(SaveNfseRule::class)($this->data(['tomador' => 'cliente']), 5);

        $this->assertSame('cliente', FinClientsNfseRegra::applicableTo(100, 'i')->tomador);
    }

    public function test_a_client_in_two_groups_gets_the_group_rule_changed_last(): void
    {
        DB::table('grupo_empresa_membro')->insert([
            ['grupo_empresa_id' => 9, 'pessoa_id' => 100, 'created_by' => 1],
            ['grupo_empresa_id' => 8, 'pessoa_id' => 100, 'created_by' => 1],
        ]);
        DB::table('fin_clients_nfse_regra')->insert([
            ['grupo_empresa_id' => 9, 'impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'a', 'updated_at' => '2026-12-01 10:00:00'],
            ['grupo_empresa_id' => 8, 'impor_expor' => 'i', 'tomador' => 'cliente', 'justificativa' => 'b', 'updated_at' => '2026-12-02 10:00:00'],
        ]);

        $this->assertSame('cliente', FinClientsNfseRegra::applicableTo(100, 'i')->tomador);
    }

    /** @return array<string, mixed> */
    private function data(array $overrides = []): array
    {
        return [...['ref_client' => 100, 'impor_expor' => 'i', 'tomador' => 'cliente', 'justificativa' => 'teste'], ...$overrides];
    }
}
