<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesExpo\Pages\ListCotacoesExpo;
use App\Filament\Resources\CotacoesExpo\Pages\ViewCotacaoExpo;
use App\Filament\Resources\CotacoesExpo\RelationManagers\ItemsRelationManager;
use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoExpoResourceTest extends TestCase
{
    use LegacySchema;

    private int $dry;

    private int $highCube;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->user('export'));
        $this->highCube = DB::table('tipo_container')->insertGetId(['nome' => "40' HC", 'tipo_embarque' => 'm']);
        $this->dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
    }

    public function test_lists_the_newest_first_with_the_legacy_reference_and_the_saved_equipment(): void
    {
        $author = DB::table('usuario')->insertGetId(['nome' => 'Maria da Silva', 'login' => 'maria', 'senha' => 'x', 'status' => 1, 'credentials' => 'export']);
        $old = $this->quotation();
        $new = $this->quotation(['created_by' => $author, 'porto_origem_id' => $this->port('BRSSZ'), 'porto_destino_id' => $this->port('CNSHA')]);
        $this->item($new, $this->highCube);
        $this->item($new, $this->dry);
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $new->getKey(), 'tipo_container_id' => $this->dry, 'quantidade' => 2]);

        $this->assertSame('MS'.str_pad((string) $new->getKey(), 4, '0', STR_PAD_LEFT).'SSZSHA/2026', $new->referencia);

        Livewire::test(ListCotacoesExpo::class)
            ->assertCanSeeTableRecords([$new, $old], inOrder: true)
            ->assertTableColumnStateSet('equipamentos', ["20' DRY"], $new)
            ->assertTableColumnFormattedStateSet('status', 'Criada', $new);
    }

    public function test_the_period_filters_compare_the_day_of_the_creation(): void
    {
        $this->travelTo('2026-11-18 16:00:00');
        $today = $this->quotation(['created_at' => '2026-11-18 14:35:00']);
        $monday = $this->quotation(['created_at' => '2026-11-16 09:00:00']);
        $lastMonth = $this->quotation(['created_at' => '2026-10-31 09:00:00']);

        Livewire::test(ListCotacoesExpo::class)
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$monday, $lastMonth])
            ->filterTable('exibir', 'semana')
            ->assertCanSeeTableRecords([$today, $monday])
            ->assertCanNotSeeTableRecords([$lastMonth])
            ->filterTable('exibir', 'mes')
            ->assertCanSeeTableRecords([$today, $monday])
            ->assertCanNotSeeTableRecords([$lastMonth]);
    }

    public function test_filters_by_the_reference_number_the_status_and_the_creation_period(): void
    {
        $a = $this->quotation(['created_at' => '2026-10-01 10:00:00']);
        $b = $this->quotation(['created_at' => '2026-11-10 10:00:00', 'status' => CotacaoExpo::FINISHED]);

        Livewire::test(ListCotacoesExpo::class)
            ->filterTable('referencia', ['referencia' => 'VS'.str_pad((string) $a->getKey(), 4, '0', STR_PAD_LEFT).'XX/2026'])
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b])
            ->removeTableFilter('referencia')
            ->filterTable('status', CotacaoExpo::FINISHED)
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a])
            ->removeTableFilter('status')
            ->filterTable('created_at', ['created_at_de' => '2026-11-01', 'created_at_ate' => '2026-11-10'])
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a]);
    }

    public function test_the_final_destination_filter_looks_in_the_address_country_state_and_city(): void
    {
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile']);
        $city = DB::table('cidades')->insertGetId(['nome' => 'Santiago']);
        $destination = fn (string $address) => DB::table('destino_final')->insertGetId(['endereco' => $address, 'pessoa_id' => 1, 'cidade_id' => $city, 'pais_id' => $country]);
        $inChile = $this->quotation(['destino_final_id' => $destination('Av. Providencia 100')]);
        $withoutDestination = $this->quotation();

        Livewire::test(ListCotacoesExpo::class)
            ->filterTable('final_destination', ['final_destination' => 'Chile'])
            ->assertCanSeeTableRecords([$inChile])
            ->assertCanNotSeeTableRecords([$withoutDestination])
            ->filterTable('final_destination', ['final_destination' => 'Providencia'])
            ->assertCanSeeTableRecords([$inChile])
            ->filterTable('final_destination', ['final_destination' => 'Lima'])
            ->assertCanNotSeeTableRecords([$inChile, $withoutDestination]);
    }

    public function test_shows_the_quotation_with_the_final_destination_and_the_blank_legacy_dates_empty(): void
    {
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile']);
        $city = DB::table('cidades')->insertGetId(['nome' => 'Santiago']);
        $destination = DB::table('destino_final')->insertGetId(['endereco' => 'Av. Providencia 100', 'zip_code' => '7500000', 'pessoa_id' => 1, 'cidade_id' => $city, 'pais_id' => $country]);
        $quotation = $this->quotation(['validade' => '0000-00-00', 'effective_date' => '2026-12-15', 'peso' => 1.5, 'destino_final_id' => $destination, 'status' => CotacaoExpo::ASSOCIATED]);
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $quotation->getKey(), 'tipo_container_id' => $this->dry, 'quantidade' => 3]);

        $this->assertNull($quotation->validade);

        Livewire::test(ViewCotacaoExpo::class, ['record' => $quotation->getKey()])
            ->assertSee('Associada a reserva')
            ->assertSee('15/12/2026')
            ->assertSee('1,5000')
            ->assertSee('Av. Providencia 100')
            ->assertSee('Zip Code: 7500000')
            ->assertSee('País: Chile')
            ->assertSee('Cidade: Santiago')
            ->assertSee("20' DRY")
            ->assertDontSee('-0001');
    }

    public function test_the_minimum_values_and_the_included_sale_follow_the_legacy_columns(): void
    {
        $quotation = $this->quotation();
        DB::table('cotacao_expo_container')->insert(['cotacao_expo_id' => $quotation->getKey(), 'tipo_container_id' => 20, 'quantidade' => 1]);
        $this->item($quotation, $this->dry, 'FRETE', ['compra_minimo' => 55, 'all_in' => 1, 'valor_venda' => 9]);

        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $quotation, 'pageClass' => ViewCotacaoExpo::class])
            ->assertSee('Compra (Min)')
            ->assertSee('55,00')
            ->assertSee('INCLUSO');
    }

    private function port(string $code): int
    {
        return DB::table('porto')->insertGetId(['nome' => $code, 'uncode' => $code, 'tipo' => 'p', 'ref_pais' => 1]);
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.random_int(1000, 999999), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function quotation(array $attributes = []): CotacaoExpo
    {
        return CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId($attributes + [
            'pessoa_id' => DB::table('pessoa')->insertGetId(['nome' => 'Cliente '.random_int(1000, 999999)]),
            'porto_origem_id' => 1,
            'porto_destino_id' => 2,
            'transit_time' => 30,
            'armador_id' => 0,
            'validade' => '2026-12-31',
            'created_at' => '2026-11-01 10:00:00',
        ]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(CotacaoExpo $quotation, ?int $equipment, string $expense = 'THC', array $attributes = []): CotacaoExpoItem
    {
        return CotacaoExpoItem::find(DB::table('cotacao_expo_item')->insertGetId($attributes + [
            'cotacao_expo_id' => $quotation->getKey(),
            'despesa_id' => DB::table('fin_expenses')->insertGetId(['name' => $expense, 'ref_currency' => 1, 'ref_unity' => 1]),
            'moeda_compra_id' => 1,
            'tipo_container_id' => $equipment,
            'tipo_cobranca' => 'c',
        ]));
    }
}
