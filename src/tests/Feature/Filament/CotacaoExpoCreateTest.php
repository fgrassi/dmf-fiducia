<?php

namespace Tests\Feature\Filament;

use App\Actions\CotacaoExpo\QuotationAttributes;
use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use App\Filament\Resources\CotacoesExpo\Pages\CreateCotacaoExpo;
use App\Models\CotacaoExpo;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoExpoCreateTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'export'])));
    }

    public function test_creates_the_quotation_with_the_default_remarks_and_opens_it(): void
    {
        $this->originMatrix($this->expense());

        $page = Livewire::test(CreateCotacaoExpo::class)
            ->assertSchemaStateSet(['observacao' => QuotationAttributes::DEFAULT_REMARKS])
            ->fillForm($this->filled())
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = CotacaoExpo::sole();
        $page->assertRedirect(CotacaoExpoResource::getUrl('view', ['record' => $quotation]));
        $this->assertSame(QuotationAttributes::DEFAULT_REMARKS, $quotation->observacao);
        $this->assertDatabaseCount('cotacao_expo_item', 1);
    }

    public function test_choosing_the_msc_adds_its_note_to_the_remarks_and_another_carrier_removes_it(): void
    {
        $other = DB::table('armador')->insertGetId(['nome' => 'ONE']);

        Livewire::test(CreateCotacaoExpo::class)
            ->set('data.armador_id', QuotationAttributes::MSC_CARRIER)
            ->assertSchemaStateSet(['observacao' => QuotationAttributes::DEFAULT_REMARKS.QuotationAttributes::MSC_NOTE])
            ->set('data.armador_id', $other)
            ->assertSchemaStateSet(['observacao' => QuotationAttributes::DEFAULT_REMARKS]);
    }

    public function test_the_lcl_does_not_mix_with_another_equipment(): void
    {
        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm($this->filled(['equipamentos' => [$this->equipment, QuotationAttributes::LCL_EQUIPMENT]]))
            ->call('create')
            ->assertHasFormErrors(['equipamentos']);

        $this->assertDatabaseCount('cotacao_expo', 0);
    }

    public function test_the_final_destination_is_an_address_of_the_chosen_client(): void
    {
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile']);
        $city = DB::table('cidades')->insertGetId(['nome' => 'Santiago']);
        $mine = DB::table('destino_final')->insertGetId(['endereco' => 'Av. Providencia 100', 'pessoa_id' => $this->client, 'cidade_id' => $city, 'pais_id' => $country]);
        $theirs = DB::table('destino_final')->insertGetId(['endereco' => 'Calle Otra 5', 'pessoa_id' => $this->client + 99, 'cidade_id' => $city, 'pais_id' => $country]);

        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm($this->filled())
            ->set('data.destino_final_id', $theirs)
            ->call('create')
            ->assertHasFormErrors(['destino_final_id'])
            ->set('data.destino_final_id', $mine)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($mine, (int) CotacaoExpo::sole()->destino_final_id);
    }

    public function test_a_new_final_destination_is_registered_for_the_chosen_client(): void
    {
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile']);
        $state = DB::table('estados')->insertGetId(['nome' => 'Metropolitana', 'paises_id' => $country]);
        $city = DB::table('cidades')->insertGetId(['nome' => 'Santiago', 'estados_id' => $state]);

        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm(['pessoa_id' => $this->client])
            ->callAction(TestAction::make('createOption')->schemaComponent('destino_final_id'), ['pais_id' => $country, 'cidade_id' => $city, 'endereco' => 'Av. Providencia 100', 'zip_code' => '7500000'])
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['Av. Providencia 100', '7500000', $country, $city],
            (function () {
                $row = DB::table('destino_final')->where('pessoa_id', $this->client)->sole();

                return [$row->endereco, $row->zip_code, $row->pais_id, $row->cidade_id];
            })(),
        );
    }

    public function test_a_new_product_can_be_registered_from_the_form(): void
    {
        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm($this->filled(['produto_id' => null]))
            ->callAction(TestAction::make('createOption')->schemaComponent('produto_id'), ['nome' => 'Soja'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Soja', CotacaoExpo::sole()->produto->nome);
    }

    public function test_shows_the_warnings_of_the_chosen_values_escaped(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['obs' => 'Frete & taxas separadas']);
        DB::table('instrucao_especial')->insert(['paises_id' => 10, 'instrucao' => 'Exige <b>fumigação</b>', 'updated_at' => '2026-10-01', 'updated_by' => 1]);
        DB::table('paises')->insert(['paises_id' => 10, 'nome' => 'China']);

        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm($this->filled())
            ->assertSeeHtml('Frete &amp; taxas separadas')
            ->assertSee('Instrução Especial - China')
            ->assertSeeHtml('Exige &lt;b&gt;fumigação&lt;/b&gt;');
    }

    public function test_a_refusal_keeps_the_user_on_the_form_with_the_reason(): void
    {
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['ctr_blacklist' => 1]);

        Livewire::test(CreateCotacaoExpo::class)
            ->fillForm($this->filled())
            ->call('create')
            ->assertNotified('O cliente selecionado está na blacklist do sistema!')
            ->assertNoRedirect();

        $this->assertDatabaseCount('cotacao_expo', 0);
    }

    public function test_the_creation_page_is_forbidden_without_the_credential(): void
    {
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Rui', 'login' => 'rui', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking,import'])));

        $this->get(CotacaoExpoResource::getUrl('create'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function filled(array $data = []): array
    {
        return $data + [
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'produto_id' => $this->product,
            'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'transit_time' => 35, 'transbordo' => 'DIRETO',
            'frequencia' => 'SEMANAL', 'validade' => '2026-12-31', 'equipamentos' => [$this->equipment],
        ];
    }
}
