<?php

namespace Tests\Feature\Filament;

use App\Actions\CotacaoExpo\QuotationAttributes;
use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use App\Filament\Resources\CotacoesExpo\Pages\EditCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\Pages\ViewCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\RelationManagers\ItemsRelationManager;
use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoExpoEditTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private CotacaoExpo $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'export'])));
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);

        $this->record = CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId([
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'produto_id' => $this->product,
            'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'transit_time' => 30, 'transbordo' => 'DIRETO',
            'frequencia' => 'Semanal', 'validade' => '2026-12-31', 'observacao' => 'Texto', 'created_at' => '2026-11-01 10:00:00', 'created_by' => 1,
        ]));
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $this->record->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 2]);
    }

    public function test_opens_filled_with_its_equipment_and_saves_the_edit_back_to_the_view(): void
    {
        $page = Livewire::test(EditCotacaoExpo::class, ['record' => $this->record->getKey()])
            ->assertSchemaStateSet(['pessoa_id' => $this->client, 'observacao' => 'Texto', 'validade' => '2026-12-31']);

        $this->assertEquals([['salvo' => true, 'tipo_container_id' => $this->equipment, 'quantidade' => 2]], array_values($page->get('data.equipamentos_linhas')));

        $page
            ->fillForm(['transit_time' => 41, 'observacao' => 'Outro texto'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(CotacaoExpoResource::getUrl('view', ['record' => $this->record]));

        $this->assertSame([41, 'Outro texto'], [$this->record->fresh()->transit_time, $this->record->fresh()->observacao]);
    }

    public function test_the_default_remarks_of_the_creation_do_not_replace_the_empty_remarks_of_a_saved_quotation(): void
    {
        DB::table('cotacao_expo')->update(['observacao' => '']);

        Livewire::test(EditCotacaoExpo::class, ['record' => $this->record->getKey()])
            ->assertSchemaStateSet(['observacao' => '']);
    }

    public function test_choosing_the_msc_adds_its_note_to_the_remarks_while_editing(): void
    {
        Livewire::test(EditCotacaoExpo::class, ['record' => $this->record->getKey()])
            ->set('data.armador_id', QuotationAttributes::MSC_CARRIER)
            ->assertSchemaStateSet(['observacao' => 'Texto'.QuotationAttributes::MSC_NOTE]);
    }

    public function test_adds_and_removes_equipment_and_changes_the_quantity(): void
    {
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $expense = $this->expense();
        $this->originMatrix($expense, ['ref_equipamento' => $dry]);

        Livewire::test(EditCotacaoExpo::class, ['record' => $this->record->getKey()])
            ->fillForm(['equipamentos_linhas' => [
                ['salvo' => true, 'tipo_container_id' => $this->equipment, 'quantidade' => 5],
                ['salvo' => false, 'tipo_container_id' => $dry, 'quantidade' => 9],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            [[$this->equipment, 5], [$dry, 1]],
            DB::table('cotacao_expo_container')->orderBy('cotacao_expo_container_id')->get()->map(fn ($row) => [$row->tipo_container_id, $row->quantidade])->all(),
        );
        $this->assertSame([$dry], DB::table('cotacao_expo_item')->pluck('tipo_container_id')->all());
    }

    public function test_a_refusal_keeps_the_user_on_the_form_with_the_reason(): void
    {
        $blocked = DB::table('pessoa')->insertGetId(['nome' => 'Bloqueada', 'ctr_blacklist' => 1]);

        Livewire::test(EditCotacaoExpo::class, ['record' => $this->record->getKey()])
            ->fillForm(['pessoa_id' => $blocked])
            ->call('save')
            ->assertNotified('O cliente selecionado está na blacklist do sistema!')
            ->assertNoRedirect();

        $this->assertSame($this->client, (int) $this->record->fresh()->pessoa_id);
    }

    public function test_the_edit_page_is_forbidden_without_the_credential_and_offered_on_the_view(): void
    {
        $this->get(CotacaoExpoResource::getUrl('edit', ['record' => $this->record]))->assertOk();
        Livewire::test(ViewCotacaoExpo::class, ['record' => $this->record->getKey()])->assertActionExists('edit');

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Rui', 'login' => 'rui', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));
        $this->get(CotacaoExpoResource::getUrl('edit', ['record' => $this->record]))->assertForbidden();
    }

    public function test_adds_an_expense_with_the_profit_and_edits_it(): void
    {
        $expense = $this->expense('Freight', 'b');

        $this->expenses()
            ->callAction(TestAction::make('create')->table(), [
                'despesa_id' => $expense, 'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'p', 'moeda_compra_id' => self::USD,
                'valor_compra' => 100, 'profit' => 30, 'local' => 1,
            ])
            ->assertHasNoFormErrors();

        $item = CotacaoExpoItem::sole();
        $this->assertEquals([130, self::USD, '1'], [$item->valor_venda, $item->moeda_venda_id, $item->local]);

        $this->expenses()
            ->mountAction(TestAction::make('edit')->table($item))
            ->assertSet('mountedActions.0.data.profit', 30.0)
            ->set('mountedActions.0.data.valor_venda', 150)
            ->assertSet('mountedActions.0.data.profit', null)
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertEquals(150, $item->fresh()->valor_venda);
    }

    public function test_the_minimums_are_asked_only_on_a_lcl_and_the_wm_rule_is_shown(): void
    {
        $wm = DB::table('fin_expenses')->insertGetId(['name' => 'Frete W/M', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'e']);

        $this->expenses()
            ->mountAction(TestAction::make('create')->table())
            ->assertFormFieldHidden('compra_minimo')
            ->assertFormFieldHidden('venda_minimo');

        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $this->record->getKey(), 'tipo_container_id' => QuotationAttributes::LCL_EQUIPMENT, 'quantidade' => 1]);

        $this->expenses()
            ->mountAction(TestAction::make('create')->table())
            ->assertFormFieldVisible('compra_minimo')
            ->unmountAction()
            ->callAction(TestAction::make('create')->table(), ['despesa_id' => $wm, 'moeda_compra_id' => self::USD, 'tipo_cobranca' => 'p'])
            ->assertNotified('Para despesas do tipo W/M é preciso informar o Custo Mínimo');

        $this->assertDatabaseCount('cotacao_expo_item', 0);
    }

    public function test_the_expense_search_follows_the_legacy_lists(): void
    {
        $this->expense('Origin fee', 'e');
        $this->expense('Both fee', 'b');
        $this->expense('Import fee', 'i');
        DB::table('fin_expenses')->insert(['name' => 'Fee W/M', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'e']);

        $this->expenses()
            ->mountAction(TestAction::make('create')->table())
            ->assertFormFieldExists('despesa_id', function (Select $field) {
                $found = implode(' | ', $field->getSearchResults('Fee'));

                return str_contains($found, 'Origin fee') && str_contains($found, 'Both fee') && ! str_contains($found, 'W/M') && ! str_contains($found, 'Import fee');
            });
    }

    public function test_sells_at_cost_and_removes_an_expense(): void
    {
        $item = $this->item(['valor_compra' => 100, 'valor_venda' => 130, 'moeda_venda_id' => self::BRL, 'compra_minimo' => 20]);

        $this->expenses()->callAction(TestAction::make('venderCusto')->table($item));
        $this->assertEquals([100, 20, self::USD], [$item->fresh()->valor_venda, $item->fresh()->venda_minimo, $item->fresh()->moeda_venda_id]);

        $this->expenses()->callAction(TestAction::make('delete')->table($item));
        $this->assertDatabaseCount('cotacao_expo_item', 0);
    }

    private function expenses(): Testable
    {
        return Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->record->fresh(), 'pageClass' => ViewCotacaoExpo::class]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(array $attributes = []): CotacaoExpoItem
    {
        return CotacaoExpoItem::find(DB::table('cotacao_expo_item')->insertGetId($attributes + [
            'cotacao_expo_id' => $this->record->getKey(), 'despesa_id' => $this->expense('Handling'), 'moeda_compra_id' => self::USD,
            'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c',
        ]));
    }
}
