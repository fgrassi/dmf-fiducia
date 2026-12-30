<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\NfseRules\Pages\ManageNfseRules;
use App\Models\FinClientsNfseRegra;
use App\Models\User;
use Filament\Actions\CreateAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class NfseRuleResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert(['pessoa_id' => 100, 'nome' => 'Cliente']);
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'financial'])));
    }

    public function test_a_rule_can_be_created_for_a_group_of_companies(): void
    {
        DB::table('grupo_empresa')->insert(['grupo_empresa_id' => 9, 'nome' => 'Grupo Sul']);

        Livewire::test(ManageNfseRules::class)
            ->callAction(CreateAction::class, ['scope' => 'grupo', 'grupo_empresa_id' => 9, 'impor_expor' => 'e', 'tomador' => 'bl', 'justificativa' => 'regra do grupo'])
            ->assertHasNoActionErrors();

        $rule = FinClientsNfseRegra::sole();
        $this->assertSame([null, 9, 'e'], [$rule->ref_client, $rule->grupo_empresa_id, $rule->impor_expor]);
    }
}
