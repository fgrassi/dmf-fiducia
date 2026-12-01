<?php

namespace Tests\Feature\Filament;

use App\Actions\CotacaoImpo\FreightSpread;
use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Filament\Resources\CotacoesImpo\Pages\EditCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\Pages\ViewCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\RelationManagers\ItemsRelationManager;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoImpoEditTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private CotacaoImpo $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);

        $this->record = $this->quotation();
        DB::table('cotacao_impo')->where('cotacao_impo_id', $this->record->getKey())->update([
            'vendedor_id' => DB::table('vendedor')->insertGetId(['nome' => 'Saiu', 'deleted_at' => '2026-01-01']),
            'incoterm_id' => DB::table('incoterm')->insertGetId(['nome' => 'FOB']),
            'transbordo' => 'DIRETO', 'frequencia' => 'Semanal', 'validade' => '0000-00-00',
        ]);
    }

    public function test_opens_filled_and_saves_an_old_quotation_whose_seller_left(): void
    {
        $this->item();

        Livewire::test(EditCotacaoImpo::class, ['record' => $this->record->getKey()])
            ->fillForm(['transit_time' => 41, 'exibir_cliente' => true])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(CotacaoImpoResource::getUrl('view', ['record' => $this->record]));

        $saved = $this->record->fresh();
        $this->assertSame([41, true, 'DIRETO', null], [$saved->transit_time, $saved->exibir_cliente, $saved->transbordo, $saved->validade]);
        // A cotação antiga sai com a linha do equipamento que a tela mostrava, sem reimportar nada.
        $this->assertSame([$this->equipment], DB::table('cotacao_impo_container')->pluck('tipo_container_id')->all());
        $this->assertCount(1, $this->items($this->record, 'despesa_id'));
    }

    public function test_changing_the_client_keeps_the_carrier_when_the_new_client_accepts_it(): void
    {
        $open = DB::table('pessoa')->insertGetId(['nome' => 'Sem lista']);
        $restricted = DB::table('pessoa')->insertGetId(['nome' => 'Com lista']);
        DB::table('pessoa_armador')->insert(['pessoa_id' => $restricted, 'armador_id' => DB::table('armador')->insertGetId(['nome' => 'ONE'])]);

        Livewire::test(EditCotacaoImpo::class, ['record' => $this->record->getKey()])
            ->fillForm(['pessoa_id' => $open])
            ->assertSchemaStateSet(['armador_id' => $this->carrier])
            ->fillForm(['pessoa_id' => $restricted])
            ->assertSchemaStateSet(['armador_id' => null]);
    }

    public function test_adds_an_expense_suggesting_the_iof_of_a_foreign_currency(): void
    {
        $expense = $this->expense('Handling');

        $this->expenses()
            ->mountAction(TestAction::make('create')->table())
            ->set('mountedActions.0.data.despesa_id', $expense)
            ->set('mountedActions.0.data.moeda_compra_id', self::USD)
            ->assertSet('mountedActions.0.data.iof', true)
            ->set('mountedActions.0.data.valor_compra', 90)
            ->set('mountedActions.0.data.profit', 10)
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(
            [['valor_compra' => 90.0, 'valor_venda' => 100.0, 'moeda_venda_id' => self::USD, 'tipo_cobranca' => 'p', 'iof' => 1]],
            $this->items($this->record, 'valor_compra', 'valor_venda', 'moeda_venda_id', 'tipo_cobranca', 'iof'),
        );
    }

    public function test_typing_a_new_sale_on_the_edit_discards_the_previous_profit(): void
    {
        $item = $this->item(['valor_compra' => 100, 'valor_venda' => 130, 'moeda_venda_id' => self::USD, 'iof' => 0]);

        $this->expenses()
            ->mountAction(TestAction::make('edit')->table($item))
            ->assertSet('mountedActions.0.data.profit', 30.0)
            ->set('mountedActions.0.data.moeda_compra_id', self::USD)
            ->assertSet('mountedActions.0.data.iof', false)
            ->set('mountedActions.0.data.valor_venda', 180)
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame([['valor_venda' => 180.0, 'iof' => 0]], $this->items($this->record, 'valor_venda', 'iof'));
    }

    public function test_shows_the_legacy_rule_and_saves_nothing(): void
    {
        $this->expenses()
            ->callAction(TestAction::make('create')->table(), ['despesa_id' => DB::table('fin_expenses')->insertGetId(['name' => 'W/M', 'ref_currency' => self::USD, 'ref_unity' => 3, 'operation_type' => 'i']), 'moeda_compra_id' => self::USD])
            ->assertNotified('Para despesas do tipo W/M é preciso informar o Custo Mínimo!');

        $this->assertDatabaseCount('cotacao_impo_item', 0);
    }

    public function test_sells_at_cost_and_removes_an_expense(): void
    {
        $item = $this->item(['valor_compra' => 100, 'valor_venda' => 130, 'moeda_venda_id' => self::BRL]);

        $this->expenses()->callAction(TestAction::make('venderCusto')->table($item));
        $this->assertSame([['valor_venda' => 100.0, 'moeda_venda_id' => self::USD]], $this->items($this->record, 'valor_venda', 'moeda_venda_id'));

        $this->expenses()->callAction(TestAction::make('delete')->table($item));
        $this->assertDatabaseCount('cotacao_impo_item', 0);
    }

    public function test_flags_the_expense_that_differs_from_the_matrix_and_clears_it_after_the_change(): void
    {
        $expense = $this->expense('Handling');
        $this->personMatrix($this->record->pessoa_id, $expense, ['expense_value' => 500]);
        $item = $this->item(['despesa_id' => $expense, 'valor_compra' => 100, 'valor_venda' => 105, 'moeda_venda_id' => self::USD]);

        $this->expenses()
            ->assertTableColumnStateSet('matriz_client', true, $item)
            ->assertTableColumnStateSet('matriz_carrier', false, $item)
            ->assertActionVisible(TestAction::make('diferencaMatrizes')->table($item))
            ->mountAction(TestAction::make('diferencaMatrizes')->table($item))
            ->assertMountedActionModalSee('Matriz Cliente: USD 500,00');

        $this->expenses()
            ->callAction(TestAction::make('edit')->table($item), ['valor_venda' => 500, 'profit' => null])
            ->assertActionHidden(TestAction::make('diferencaMatrizes')->table($item));
    }

    public function test_shows_the_freight_spread_warning_below_the_expenses(): void
    {
        $this->item();

        $this->expenses()->assertDontSee('Diferença de Spread');

        $this->mock(FreightSpread::class)->shouldReceive('__invoke')->andReturn([[
            'currency' => 'Dólar (USD)', 'cost' => 2700.0, 'carrier_rate' => 6.21, 'sale' => 3300.0,
            'client_rate' => 5.6925, 'difference' => -0.5175, 'difference_brl' => -1397.25,
        ]]);

        $this->expenses()
            ->assertSee('Diferença de Spread')
            ->assertSee('6,2100')
            ->assertSee('R$ -1.397,25');
    }

    private function expenses(): Testable
    {
        return Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $this->record->fresh(), 'pageClass' => ViewCotacaoImpo::class]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(array $attributes = []): CotacaoImpoItem
    {
        return CotacaoImpoItem::find(DB::table('cotacao_impo_item')->insertGetId($attributes + [
            'cotacao_impo_id' => $this->record->getKey(), 'despesa_id' => $this->expense('Handling'), 'moeda_compra_id' => self::USD,
            'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c',
        ]));
    }
}
