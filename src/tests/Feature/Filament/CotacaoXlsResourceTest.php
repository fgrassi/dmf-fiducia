<?php

namespace Tests\Feature\Filament;

use App\Actions\CotacaoXls\CreateTariff;
use App\Filament\Resources\CotacoesXls\CotacaoXlsResource;
use App\Filament\Resources\CotacoesXls\Pages\ListCotacoesXls;
use App\Filament\Resources\CotacoesXls\Pages\ViewCotacaoXls;
use App\Filament\Resources\CotacoesXls\RelationManagers\FeesRelationManager;
use App\Filament\Resources\CotacoesXls\RelationManagers\RoutesRelationManager;
use App\Models\CotacaoXls;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoXlsResourceTest extends TestCase
{
    use LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente'], ['pessoa_id' => 2, 'nome' => 'Outro']]);
        DB::table('armador')->insert([['armador_id' => 1, 'nome' => 'MSC'], ['armador_id' => 2, 'nome' => 'Maersk']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai', 'tipo' => 'p'], ['porto_id' => 2, 'nome' => 'Santos', 'tipo' => 'p']]);
        DB::table('tipo_container')->insert([['tipo_container_id' => 6, 'nome' => '20DC'], ['tipo_container_id' => 7, 'nome' => '40HC']]);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('fin_expenses')->insert([['id' => 13, 'name' => 'Desconsolidação', 'operation_type' => 'i'], ['id' => 30, 'name' => 'THC', 'operation_type' => 'b']]);
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
        $this->actingAs($this->user);
    }

    public function test_creates_the_tariff_and_opens_it(): void
    {
        $page = Livewire::test(ListCotacoesXls::class)
            ->callAction('novo', ['cliente_id' => 1, 'armadores' => [1, 2], 'equipamentos' => [6]])
            ->assertHasNoFormErrors();

        $tariff = CotacaoXls::sole();
        $page->assertRedirect(CotacaoXlsResource::getUrl('view', ['record' => $tariff]));
        $this->assertSame(2, $tariff->items()->count());
    }

    public function test_the_list_shows_today_by_day_and_needs_import_or_manager(): void
    {
        $today = CotacaoXls::create(['cliente_id' => 1, 'created_by' => $this->user->getKey(), 'created_at' => now()->setTime(15, 0)]);
        $old = CotacaoXls::create(['cliente_id' => 1, 'created_by' => $this->user->getKey(), 'created_at' => now()->subMonths(2)]);

        Livewire::test(ListCotacoesXls::class)
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$old]);

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1, 'credentials' => 'export'])));
        $this->assertFalse(CotacaoXlsResource::canAccess());
    }

    public function test_the_view_page_downloads_the_excel_changes_equipments_and_duplicates(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);

        Livewire::test(ViewCotacaoXls::class, ['record' => $tariff->getKey()])
            ->callAction('excel', ['armador' => true])
            ->assertFileDownloaded('tarifario_dmf.xlsx');

        Livewire::test(ViewCotacaoXls::class, ['record' => $tariff->getKey()])
            ->callAction('incluirEquipamento', ['tipo_container_id' => 7]);
        $this->assertSame([6, 7], $tariff->equipmentIds()->all());

        Livewire::test(ViewCotacaoXls::class, ['record' => $tariff->getKey()])
            ->callAction('removerEquipamento', ['tipo_container_id' => 6]);
        $this->assertSame([7], $tariff->equipmentIds()->all());

        $page = Livewire::test(ViewCotacaoXls::class, ['record' => $tariff->getKey()])
            ->callAction('duplicar', ['cliente_id' => 2])
            ->assertNotified('Registro duplicado com sucesso!');

        $copy = CotacaoXls::query()->whereKeyNot($tariff->getKey())->sole();
        $page->assertRedirect(CotacaoXlsResource::getUrl('view', ['record' => $copy]));
        $this->assertSame(2, (int) $copy->cliente_id);
    }

    public function test_edits_the_route_and_its_freight_in_the_table(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);
        $route = $tariff->items()->sole();
        $routes = fn () => Livewire::test(RoutesRelationManager::class, ['ownerRecord' => $tariff->fresh(), 'pageClass' => ViewCotacaoXls::class]);

        $routes()
            ->callAction(TestAction::make('edit')->table($route), ['armador_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2])
            ->assertHasNoFormErrors();
        $this->assertSame(2, (int) $route->refresh()->porto_destino_id);
        $this->assertDatabaseHas('cotacao_xls_armador_despesa', ['cotacao_xls_id' => $tariff->getKey(), 'despesa_id' => 13, 'porto_id' => 2]);

        $routes()
            ->callAction(TestAction::make('frete_6')->table($route), ['moeda_id' => 2, 'valor' => 1200, 'profit' => 80])
            ->callAction(TestAction::make('transit_time')->table($route), ['transit_time' => 35]);
        $routes()->assertSee('USD 1.200,00')->assertSee('Profit 80,00');
        $freight = $route->valores()->sole();
        $this->assertSame([1200.0, 80.0, 35], [(float) $freight->valor, (float) $freight->profit, (int) $route->refresh()->transit_time]);

        $routes()->callAction(TestAction::make('incluirArmador')->table(), ['armador_id' => 2]);
        $this->assertSame([1, 2], $tariff->carrierIds()->all());
    }

    public function test_adds_edits_a_new_cell_and_removes_a_fee(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6, 7], $this->user);
        $tariff->items()->sole()->update(['porto_destino_id' => 2]);
        $fees = fn () => Livewire::test(FeesRelationManager::class, ['ownerRecord' => $tariff->fresh(), 'pageClass' => ViewCotacaoXls::class, 'armadorId' => 1]);

        $fees()->callAction(TestAction::make('incluirDespesa')->table(), ['despesa_id' => 30]);
        $this->assertSame(2, $tariff->despesas()->where('despesa_id', 30)->count());

        $row = $tariff->despesas()->where('despesa_id', 30)->orderBy('cotacao_xls_armador_despesa_id')->first();
        $tariff->despesas()->where('despesa_id', 30)->where('tipo_container_id', 7)->delete();
        $fees()
            ->assertCanSeeTableRecords([$row])
            ->callAction(TestAction::make('taxa_2_7')->table($row), ['moeda_id' => 2, 'valor' => null, 'profit' => 15]);
        $this->assertDatabaseHas('cotacao_xls_armador_despesa', ['despesa_id' => 30, 'tipo_container_id' => 7, 'moeda_id' => 2, 'profit' => 15, 'valor' => null]);

        $fees()->assertSee('Profit 15,00')->assertSee('definir');

        $fees()->callAction(TestAction::make('remover')->table($row));
        $this->assertSame(0, $tariff->despesas()->where('despesa_id', 30)->count());
    }

    public function test_the_fees_are_one_table_per_carrier(): void
    {
        $tariff = app(CreateTariff::class)(1, [1, 2], [6], $this->user);
        $tariff->items()->update(['porto_destino_id' => 2]);
        $fees = fn (int $carrierId) => Livewire::test(FeesRelationManager::class, ['ownerRecord' => $tariff->fresh(), 'pageClass' => ViewCotacaoXls::class, 'armadorId' => $carrierId]);
        $fees(1)->callAction(TestAction::make('incluirDespesa')->table(), ['despesa_id' => 30]);

        $group = Livewire::test(ViewCotacaoXls::class, ['record' => $tariff->getKey()])->instance()->getRelationManagers()[1];
        $this->assertEqualsCanonicalizing([1, 2], array_map(fn ($manager) => $manager->getProperties()['armadorId'], $group->getManagers()));
        $fees(1)->assertCountTableRecords(1)->assertSee('MSC');
        $fees(2)->assertCountTableRecords(0)->assertSee('Maersk');
    }
}
