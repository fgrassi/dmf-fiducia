<?php

namespace Tests\Feature\Filament;

use App\Actions\AgentDirectory\AddAgentToCountry;
use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\AgentDirectory\Pages\CountryAgents;
use App\Filament\Resources\AgentDirectory\Pages\ListDirectoryCountries;
use App\Filament\Resources\AgentDirectory\Pages\SearchDirectoryAgents;
use App\Models\AgentePais;
use App\Models\Pais;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentDirectoryResourceTest extends TestCase
{
    use LegacySchema;

    public function test_only_auxiliares_open_the_directory(): void
    {
        $this->actingAs($this->user('import'))->get(AgentDirectoryResource::getUrl())->assertForbidden();
        $this->actingAs($this->user('auxiliares'))->get(AgentDirectoryResource::getUrl())->assertOk();
    }

    public function test_lists_only_countries_with_agents_and_only_released_ones_outside_director(): void
    {
        $released = $this->country('Chile', 's');
        $hidden = $this->country('Peru', 'n');
        $empty = $this->country('Bolivia', 's');
        $this->agentIn($released, 5);
        $this->agentIn($hidden, 6);

        $this->actingAs($this->user('auxiliares'));
        Livewire::test(ListDirectoryCountries::class)
            ->assertCanSeeTableRecords([$released])
            ->assertCanNotSeeTableRecords([$hidden, $empty]);

        $this->get(AgentDirectoryResource::getUrl('country', ['record' => $hidden]))->assertNotFound();

        $this->actingAs($this->user('auxiliares', 'director'));
        Livewire::test(ListDirectoryCountries::class)
            ->assertCanSeeTableRecords([$released, $hidden])
            ->assertCanNotSeeTableRecords([$empty]);
        $this->get(AgentDirectoryResource::getUrl('country', ['record' => $hidden]))->assertOk();
    }

    public function test_agents_shown_depend_on_restriction_and_operation_credentials(): void
    {
        $country = $this->country('Chile', 's');
        $both = $this->agentIn($country, 5, ['impor_expor' => 'a']);
        $import = $this->agentIn($country, 6, ['impor_expor' => 'i']);
        $export = $this->agentIn($country, 7, ['impor_expor' => 'e']);
        $undefined = $this->agentIn($country, 8, ['impor_expor' => null]);
        $restricted = $this->agentIn($country, 9, ['impor_expor' => 'a', 'restricao' => 1]);

        $cases = [
            [['director'], [$both, $import, $export, $undefined, $restricted]],
            [['financial'], [$both, $import, $export, $undefined]],
            [['import', 'export'], [$both, $import, $export, $undefined]],
            [['import'], [$both, $import, $undefined]],
            [['export'], [$both, $export, $undefined]],
            [[], []],
        ];

        foreach ($cases as [$credentials, $visible]) {
            $this->actingAs($this->user('auxiliares', ...$credentials));

            Livewire::test(CountryAgents::class, ['record' => $country->getKey()])
                ->assertCanSeeTableRecords($visible)
                ->assertCountTableRecords(count($visible));
        }
    }

    public function test_director_adds_an_agent_with_a_contact_and_cannot_add_it_twice(): void
    {
        $country = $this->country('Chile', 's');
        $this->agent(5, 'Agente Novo');
        $this->actingAs($director = $this->user('auxiliares', 'director'));

        Livewire::test(CountryAgents::class, ['record' => $country->getKey()])
            ->callAction('addAgent', ['agente_id' => 5, 'nome' => 'João', 'email' => 'joao@agente.cl'])
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('agente_pais', ['agente_id' => 5, 'pais_id' => $country->getKey(), 'ordem' => 1, 'created_by' => $director->getKey()]);
        $this->assertDatabaseHas('agente_contato', ['ref_pessoa' => 5, 'name' => 'João', 'email' => 'joao@agente.cl']);
        $this->assertSame($country->getKey(), (int) DB::table('pessoa')->where('pessoa_id', 5)->value('paises_id'));

        $added = app(AddAgentToCountry::class)(5, $country->getKey(), 'Outro', 'x@y.z', $director->getKey());

        $this->assertFalse($added);
        $this->assertSame(1, AgentePais::where('agente_id', 5)->count());
    }

    public function test_only_director_edits_restricts_and_removes(): void
    {
        $usa = $this->country('Estados Unidos', 's', AgentePais::USA);
        $row = $this->agentIn($usa, 5, ['impor_expor' => 'a']);

        $this->actingAs($this->user('auxiliares', 'financial'));
        Livewire::test(CountryAgents::class, ['record' => $usa->getKey()])
            ->assertActionHidden(TestAction::make('edit')->table($row))
            ->assertActionHidden(TestAction::make('restriction')->table($row))
            ->assertActionHidden(TestAction::make('remove')->table($row))
            ->assertActionHidden('addAgent')
            ->assertActionHidden('release')
            ->assertActionHidden('countryNote');

        $this->actingAs($this->user('auxiliares', 'director'));
        Livewire::test(CountryAgents::class, ['record' => $usa->getKey()])
            ->callAction(TestAction::make('edit')->table($row), [
                'nome' => 'Agente Renomeado', 'ordem' => 3, 'impor_expor' => 'e', 'restricao_exw' => true,
                'valor_restricao_exw' => 1500.5, 'usar_bl_agente' => true, 'obs' => 'Só FCL',
            ])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('restriction')->table($row))
            ->callAction('release')
            ->callAction('countryNote', ['observacao' => 'Só pelo diretor']);

        $row->refresh();
        $this->assertSame([3, 'e', 's', 1500.5, 'Só FCL', 1], [(int) $row->ordem, $row->impor_expor, $row->restricao_exw, (float) $row->valor_restricao_exw, $row->obs, (int) $row->restricao]);
        $this->assertSame(['Agente Renomeado', 1], [DB::table('pessoa')->where('pessoa_id', 5)->value('nome'), (int) DB::table('pessoa')->where('pessoa_id', 5)->value('usar_bl_agente')]);
        $this->assertSame('n', $usa->fresh()->ctr_diretorio);
        $this->assertSame('Só pelo diretor', $usa->fresh()->observacao);

        Livewire::test(CountryAgents::class, ['record' => $usa->getKey()])
            ->callAction(TestAction::make('remove')->table($row));

        $this->assertDatabaseMissing('agente_pais', ['agente_pais_id' => $row->getKey()]);
    }

    public function test_search_finds_agents_by_authorized_contact_email(): void
    {
        $chile = $this->country('Chile', 's');
        $peru = $this->country('Peru', 'n');
        $found = $this->agentIn($chile, 5);
        $other = $this->agentIn($peru, 6);
        DB::table('agente_contato')->insert([
            ['ref_pessoa' => 5, 'email' => 'ops@cargo.cl', 'autorizado' => '1', 'created_at' => now()],
            ['ref_pessoa' => 6, 'email' => 'ops@cargo.pe', 'autorizado' => '0', 'created_at' => now()],
        ]);
        $this->actingAs($this->user('auxiliares', 'financial'));

        Livewire::test(SearchDirectoryAgents::class)
            ->assertCanSeeTableRecords([$found, $other])
            ->filterTable('email', ['email' => 'ops@cargo'])
            ->assertCanSeeTableRecords([$found])
            ->assertCanNotSeeTableRecords([$other]);
    }

    private function country(string $name, string $released, ?int $id = null): Pais
    {
        return Pais::create(array_filter(['paises_id' => $id, 'nome' => $name, 'uncode' => 'XX', 'ctr_diretorio' => $released]));
    }

    private function agent(int $id, string $name): void
    {
        DB::table('pessoa')->insertOrIgnore(['pessoa_id' => $id, 'nome' => $name]);
        DB::table('pessoa_tipo_pessoa')->insertOrIgnore(['pessoa_id' => $id, 'tipo_pessoa_id' => 1]);
    }

    /** @param array<string, mixed> $attributes */
    private function agentIn(Pais $country, int $agentId, array $attributes = []): AgentePais
    {
        $this->agent($agentId, "Agente {$agentId}");

        return AgentePais::create($attributes + ['pais_id' => $country->getKey(), 'agente_id' => $agentId, 'created_by' => 1, 'ordem' => 1]);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
