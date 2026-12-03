<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesImpoAereo\CotacaoImpoAereoResource;
use App\Filament\Resources\CotacoesImpoAereo\Pages\CreateCotacaoImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\Pages\EditCotacaoImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\Pages\ListCotacoesImpoAereo;
use App\Filament\Resources\CotacoesImpoAereo\RelationManagers\ItemsRelationManager;
use App\Models\CotacaoImpoAereo;
use App\Models\CotacaoImpoAereoItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoImpoAereoResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente', 'ctr_blacklist' => 0], ['pessoa_id' => 2, 'nome' => 'Bloqueado', 'ctr_blacklist' => 1]]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai', 'tipo' => 'a'], ['porto_id' => 2, 'nome' => 'Guarulhos', 'tipo' => 'a']]);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('fin_expenses')->insert(['id' => 80, 'name' => 'Fuel', 'ref_unity' => 1, 'operation_type' => 'i']);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Bia']);
        DB::table('incoterm')->insert(['incoterm_id' => 1, 'nome' => 'FCA']);
        DB::table('cia_aerea')->insert(['id' => 1, 'name' => 'LATAM']);
        DB::table('tipo_container')->insert(['tipo_container_id' => 20, 'nome' => 'Aéreo', 'tipo' => 'aereo', 'tipo_embarque' => 'a']);
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));
    }

    public function test_creates_the_quotation_and_opens_its_edit_page(): void
    {
        $page = Livewire::test(CreateCotacaoImpoAereo::class)
            ->fillForm($this->filled())
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = CotacaoImpoAereo::sole();
        $page->assertRedirect(CotacaoImpoAereoResource::getUrl('edit', ['record' => $quotation]));
        $this->assertStringStartsWith('REFAS', $quotation->referencia);
    }

    public function test_a_blacklisted_client_is_refused(): void
    {
        Livewire::test(CreateCotacaoImpoAereo::class)
            ->fillForm($this->filled(['pessoa_id' => 2]))
            ->call('create')
            ->assertNotified('O cliente selecionado está na blacklist do sistema!');

        $this->assertDatabaseCount('cotacao_impo_aereo', 0);
    }

    public function test_adds_sells_at_cost_and_removes_an_expense(): void
    {
        $quotation = CotacaoImpoAereo::create(['referencia' => 'REFAS1-26', ...$this->filled()]);
        $expenses = fn () => Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $quotation->fresh(), 'pageClass' => EditCotacaoImpoAereo::class]);

        $expenses()
            ->callAction(TestAction::make('create')->table(), ['despesa_id' => 80, 'tipo_container_id' => 20, 'moeda_compra_id' => 2, 'valor_compra' => 90, 'profit' => 10])
            ->assertHasNoFormErrors();

        $item = CotacaoImpoAereoItem::sole();
        $this->assertSame([100.0, 2, 'f', 'p'], [$item->valor_venda, (int) $item->moeda_venda_id, $item->tipo_despesa, $item->tipo_cobranca]);

        $item->forceFill(['valor_venda' => 150])->save();
        $expenses()->callAction(TestAction::make('venderCusto')->table($item));
        $this->assertSame(90.0, $item->refresh()->valor_venda);

        $expenses()->callAction(TestAction::make('delete')->table($item));
        $this->assertDatabaseCount('cotacao_impo_aereo_item', 0);
    }

    public function test_the_edit_page_downloads_the_pdf_and_duplicates(): void
    {
        $quotation = CotacaoImpoAereo::create(['referencia' => 'REFAS1-26', ...$this->filled()]);

        Livewire::test(EditCotacaoImpoAereo::class, ['record' => $quotation->getKey()])
            ->callAction('gerarPdf')
            ->assertFileDownloaded();

        $page = Livewire::test(EditCotacaoImpoAereo::class, ['record' => $quotation->getKey()])
            ->callAction('duplicar')
            ->assertNotified('Registro duplicado com sucesso!');

        $copy = CotacaoImpoAereo::query()->whereKeyNot($quotation->getKey())->sole();
        $page->assertRedirect(CotacaoImpoAereoResource::getUrl('edit', ['record' => $copy]));
    }

    public function test_the_list_shows_today_by_day_and_needs_import_or_manager(): void
    {
        $today = CotacaoImpoAereo::create(['referencia' => 'REFAS1-26', 'created_at' => now()->setTime(15, 0), ...$this->filled()]);
        $old = CotacaoImpoAereo::create(['referencia' => 'REFAS2-26', 'created_at' => now()->subMonths(2), ...$this->filled()]);

        Livewire::test(ListCotacoesImpoAereo::class)
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$old]);

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1, 'credentials' => 'export'])));
        $this->assertFalse(CotacaoImpoAereoResource::canAccess());
    }

    /** @return array<string, mixed> */
    private function filled(array $overrides = []): array
    {
        return [
            'vendedor_id' => 1, 'pessoa_id' => 1, 'cia_aerea_id' => 1, 'incoterm_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2,
            'transit_time' => '5', 'frequencia' => 'Diária', 'validade' => '2026-12-31', ...$overrides,
        ];
    }
}
