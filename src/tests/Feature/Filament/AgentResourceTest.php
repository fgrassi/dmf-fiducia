<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AgentDirectory\AgentDirectoryResource;
use App\Filament\Resources\Agents\AgentResource;
use App\Filament\Resources\Agents\Pages\EditAgent;
use App\Filament\Resources\Agents\Pages\ManageAgentContacts;
use App\Filament\Resources\Agents\Pages\ManageAgentExpenses;
use App\Filament\Resources\Agents\Pages\ManageAgentOffices;
use App\Filament\Resources\Agents\Pages\ViewAgent;
use App\Filament\Resources\Agents\RelationManagers\NotesRelationManager;
use App\Models\AgenteContato;
use App\Models\MatrizDespesaPessoa;
use App\Models\Pessoa;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentResourceTest extends TestCase
{
    use LegacySchema;

    public function test_directory_opens_the_agent_page_instead_of_the_company(): void
    {
        $agent = $this->agent();
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile', 'ctr_diretorio' => 's'], 'paises_id');
        DB::table('agente_pais')->insert(['agente_id' => $agent->getKey(), 'pais_id' => $country, 'ordem' => 1, 'restricao' => 0, 'created_at' => now(), 'created_by' => 1]);

        $this->actingAs($this->user('auxiliares', 'director'))
            ->get(AgentDirectoryResource::getUrl('country', ['record' => $country]))
            ->assertOk()
            ->assertSee(AgentResource::getUrl('view', ['record' => $agent]), false);
    }

    public function test_agent_pages_open_for_auxiliares_and_the_list_only_for_director(): void
    {
        $agent = $this->agent();
        $company = Pessoa::find(DB::table('pessoa')->insertGetId(['nome' => 'Cliente'], 'pessoa_id'));

        $this->actingAs($this->user('import'))->get(AgentResource::getUrl('view', ['record' => $agent]))->assertForbidden();

        $this->actingAs($this->user('auxiliares'));
        $this->get(AgentResource::getUrl('view', ['record' => $agent]))->assertOk()->assertSee('Agente Chile');
        $this->get(AgentResource::getUrl('view', ['record' => $company]))->assertNotFound();
        $this->get(AgentResource::getUrl())->assertForbidden();

        $this->actingAs($this->user('director'))->get(AgentResource::getUrl())->assertOk();
    }

    public function test_save_keeps_fields_the_user_cannot_change_and_records_the_history(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(EditAgent::class, ['record' => $agent->getKey()])
            ->fillForm(['nome' => 'Outro Nome', 'razao_social' => 'Agente Chile SpA', 'histCompleto' => 'true'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(AgentResource::getUrl('view', ['record' => $agent]));

        $agent->refresh();
        $this->assertSame(['Agente Chile', 'Agente Chile SpA', 'true'], [$agent->nome, $agent->razao_social, $agent->histCompleto]);
        $history = DB::table('historico_pessoa')->where('pessoa_id', $agent->getKey())->first();
        $this->assertSame('Atualização dos dados', $history->assunto);
        $this->assertStringContainsString('<p>Razão Social: Agente Chile SpA</p><p>Telefone 1: </p>', $history->historico);
        $this->assertStringContainsString('<p>Receber Históricos Completos: Sim</p>', $history->historico);
    }

    public function test_contact_outside_the_domain_waits_for_approval_unless_added_by_director(): void
    {
        $agent = $this->agent();
        $contact = ['name' => 'Juan', 'email' => 'juan@gmail.com', 'justificativa' => 'Usa e-mail pessoal', 'telefone' => '111', 'celular' => '999', 'operacao' => 'i'];

        $this->actingAs($this->user('auxiliares'));
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('create')->table(), $contact)
            ->assertHasNoFormErrors()
            ->assertNotified('O contato foi adicionado, mas está pendente de aprovação!');

        $pending = AgenteContato::sole();
        $this->assertSame(['0', '111', '999'], [$pending->autorizado, $pending->telefone, $pending->celular]);
        $this->assertSame(2325, (int) DB::table('cmn_messages_recipients')->value('recipient'));
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])->assertCanNotSeeTableRecords([$pending]);

        $this->actingAs($this->user('auxiliares', 'director'));
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('create')->table(), $contact)
            ->assertHasNoFormErrors();

        $this->assertSame('1', AgenteContato::latest('id')->value('autorizado'));
        $this->assertSame(1, DB::table('cmn_messages')->count());
    }

    public function test_only_director_moves_a_contact_email_outside_the_domain(): void
    {
        $agent = $this->agent();
        $contact = $this->contact($agent, 'i');
        $edit = TestAction::make('edit')->table($contact);

        $this->actingAs($this->user('auxiliares'));
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction($edit, ['name' => 'Contato', 'email' => 'x@gmail.com'])
            ->assertHasFormErrors(['email']);
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction($edit, ['name' => 'Novo nome', 'email' => 'c@agente.cl'])
            ->assertHasNoFormErrors();

        $this->actingAs($this->user('auxiliares', 'director'));
        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction($edit, ['name' => 'Novo nome', 'email' => 'x@gmail.com'])
            ->assertHasNoFormErrors();

        $this->assertSame('x@gmail.com', $contact->fresh()->email);
    }

    public function test_justification_is_required_only_for_an_email_outside_the_domain(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('create')->table(), ['name' => 'Juan', 'email' => 'juan@gmail.com'])
            ->assertHasFormErrors(['justificativa' => 'required']);

        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('create')->table(), ['name' => 'Ana', 'email' => 'ana@agente.cl'])
            ->assertHasNoFormErrors();

        $this->assertSame('1', AgenteContato::sole()->autorizado);
    }

    public function test_last_contact_of_an_operation_cannot_be_deleted(): void
    {
        $agent = $this->agent();
        $import = $this->contact($agent, 'i');
        $export = $this->contact($agent, 'e');
        $otherExport = $this->contact($agent, 'e');
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(ManageAgentContacts::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('delete')->table($import))
            ->assertNotified('Não foi possível excluir o contato. Pelo menos um contato deste tipo deve estar cadastrado!')
            ->callAction(TestAction::make('delete')->table($export));

        $this->assertSame([$import->id, $otherExport->id], AgenteContato::orderBy('id')->pluck('id')->all());
    }

    public function test_courier_cost_records_who_changed_it(): void
    {
        $agent = $this->agent();
        $currency = DB::table('cmn_currencies')->insertGetId(['name' => 'Dólar', 'symbol' => 'USD']);
        $user = $this->user('auxiliares');
        $this->actingAs($user);

        Livewire::test(ViewAgent::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('courier_dmf')->schemaComponent('courier', schema: 'infolist'), ['currency' => $currency, 'value' => '35.5'])
            ->assertHasNoFormErrors();

        $agent->refresh();
        $this->assertSame([$currency, 35.5, $user->getKey()], [(int) $agent->moeda_custo_courier_dmf_id, (float) $agent->custo_courier_dmf, (int) $agent->updated_by_custo_courier_dmf]);
        $this->assertNotNull($agent->updated_at_custo_courier_dmf);
        $this->assertNull($agent->custo_courier_agente);
    }

    public function test_expense_matrix_lists_only_current_expenses_and_adds_them_to_the_agent(): void
    {
        $agent = $this->agent();
        $expense = DB::table('fin_expenses')->insertGetId(['name' => 'Handling']);
        $currency = DB::table('cmn_currencies')->insertGetId(['name' => 'Dólar', 'symbol' => 'USD']);
        $row = ['pessoa_id' => $agent->getKey(), 'ref_expense' => $expense, 'ref_currency' => $currency, 'billing' => 'p', 'expense_value' => 10, 'created_at' => '2026-01-01', 'created_by' => 1];
        $expired = MatrizDespesaPessoa::create([...$row, 'due_from' => '2026-01-01', 'due_to' => '2026-02-01']);
        $current = MatrizDespesaPessoa::create([...$row, 'due_from' => '2026-02-01', 'due_to' => null]);
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(ManageAgentExpenses::class, ['record' => $agent->getKey()])
            ->assertCanSeeTableRecords([$current])
            ->assertCanNotSeeTableRecords([$expired])
            ->callAction(TestAction::make('create')->table(), [
                'ref_expense' => $expense,
                'billing' => 'p',
                'impor_expor' => 'i',
                'ref_currency' => $currency,
                'expense_value' => 12,
                'due_from' => '2026-12-01',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame($agent->getKey(), (int) MatrizDespesaPessoa::latest('id')->value('pessoa_id'));
        $this->assertSame('2026-12-01', substr((string) $current->fresh()->due_to, 0, 10));
    }

    public function test_office_without_nif_is_saved_with_an_empty_nif(): void
    {
        $agent = $this->agent();
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(ManageAgentOffices::class, ['record' => $agent->getKey()])
            ->callAction(TestAction::make('create')->table(), ['nome' => 'Santiago', 'observacoes' => 'Av. Providencia 100'])
            ->assertHasNoFormErrors();

        $this->assertSame(['Santiago', '', $agent->getKey()], array_values((array) DB::table('escritorio')->first(['nome', 'nif', 'pessoa_id'])));
    }

    public function test_follow_up_is_added_on_the_agent_page_with_its_author(): void
    {
        $agent = $this->agent();
        $user = $this->user('auxiliares');
        $this->actingAs($user);

        Livewire::test(NotesRelationManager::class, ['ownerRecord' => $agent, 'pageClass' => ViewAgent::class])
            ->callAction(TestAction::make('create')->table(), ['observacao' => 'Cotação enviada'])
            ->assertHasNoFormErrors();

        $this->assertSame(['Cotação enviada', $user->getKey()], [DB::table('agente_obs')->value('observacao'), (int) DB::table('agente_obs')->value('created_by')]);
    }

    private function agent(): Pessoa
    {
        $id = DB::table('pessoa')->insertGetId(['nome' => 'Agente Chile', 'domain' => 'agente.cl'], 'pessoa_id');
        DB::table('pessoa_tipo_pessoa')->insert(['pessoa_id' => $id, 'tipo_pessoa_id' => AgentResource::AGENT_TYPE]);

        return Pessoa::find($id);
    }

    private function contact(Pessoa $agent, string $operation): AgenteContato
    {
        return $agent->agentContacts()->create(['name' => 'Contato', 'email' => 'c@agente.cl', 'operacao' => $operation, 'autorizado' => '1', 'created_at' => now()]);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
