<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Filament\Resources\CotacoesImpo\Pages\CreateCotacaoImpo;
use App\Models\CotacaoImpo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoImpoCreateTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private int $seller;

    private int $incoterm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));
        $this->seller = DB::table('vendedor')->insertGetId(['nome' => 'Bia']);
        $this->incoterm = DB::table('incoterm')->insertGetId(['nome' => 'FOB']);
    }

    public function test_creates_the_quotation_with_the_screen_defaults_and_opens_it(): void
    {
        $this->carrierMatrix($this->expense());

        $page = Livewire::test(CreateCotacaoImpo::class)
            ->fillForm($this->filled())
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = CotacaoImpo::sole();
        $page->assertRedirect(CotacaoImpoResource::getUrl('view', ['record' => $quotation]));
        $this->assertSame(
            [true, 'n', 's', 1],
            [$quotation->mostra_armador, $quotation->mostra_somatorio, $quotation->mostra_somatorio_iof, $quotation->qtd_bl],
        );
        $this->assertSame([['valor_compra' => 100.0]], $this->items($quotation, 'valor_compra'));
    }

    public function test_only_offers_the_clients_carriers_when_the_client_has_a_list(): void
    {
        $allowed = DB::table('armador')->insertGetId(['nome' => 'ONE']);
        DB::table('pessoa_armador')->insert(['pessoa_id' => $this->client, 'armador_id' => $allowed]);

        Livewire::test(CreateCotacaoImpo::class)
            ->fillForm($this->filled())
            ->call('create')
            ->assertHasFormErrors(['armador_id']);

        $this->assertDatabaseCount('cotacao_impo', 0);
    }

    public function test_asks_for_the_agent_contact_only_for_clients_that_require_it(): void
    {
        $demanding = DB::table('pessoa')->insertGetId(['nome' => 'Exigente', 'ctt_agente' => 1]);

        Livewire::test(CreateCotacaoImpo::class)
            ->assertFormFieldHidden('ctt_agente')
            ->fillForm(['pessoa_id' => $this->client])
            ->assertFormFieldHidden('ctt_agente')
            ->fillForm($this->filled(['pessoa_id' => $demanding]))
            ->assertFormFieldVisible('ctt_agente')
            ->call('create')
            ->assertHasFormErrors(['ctt_agente' => 'required']);
    }

    public function test_changing_the_client_clears_the_carrier(): void
    {
        $other = DB::table('pessoa')->insertGetId(['nome' => 'Outra']);

        Livewire::test(CreateCotacaoImpo::class)
            ->fillForm($this->filled())
            ->set('data.pessoa_id', $other)
            ->assertSchemaStateSet(['armador_id' => null]);
    }

    public function test_shows_the_warnings_of_the_chosen_values_escaped(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['obs_cotacao' => 'Frete & taxas separadas']);

        Livewire::test(CreateCotacaoImpo::class)
            ->fillForm($this->filled())
            ->assertSee('Cliente não está vinculado a nenhum vendedor')
            ->assertSee('Não há Despachante/Matriz de Despesa cadastrado para o Porto de Destino')
            ->assertSeeHtml('Frete &amp; taxas separadas');
    }

    public function test_a_refusal_keeps_the_user_on_the_form_with_the_reason(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctr_blacklist' => 1]);

        Livewire::test(CreateCotacaoImpo::class)
            ->fillForm($this->filled())
            ->call('create')
            ->assertNotified('O cliente selecionado está na blacklist do sistema!')
            ->assertNoRedirect();

        $this->assertDatabaseCount('cotacao_impo', 0);
    }

    public function test_the_creation_page_is_forbidden_without_the_credential(): void
    {
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Rui', 'login' => 'rui', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking,export'])));

        $this->get(CotacaoImpoResource::getUrl('create'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function filled(array $data = []): array
    {
        return $data + [
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'porto_origem_id' => $this->origin,
            'porto_destino_id' => $this->destination, 'incoterm_id' => $this->incoterm, 'transit_time' => 35, 'transbordo' => 'DIRETO',
            'frequencia' => 'SEMANAL', 'validade_max' => '2026-12-31', 'equipamentos' => [$this->equipment],
        ];
    }
}
