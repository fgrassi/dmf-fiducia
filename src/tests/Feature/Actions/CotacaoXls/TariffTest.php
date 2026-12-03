<?php

namespace Tests\Feature\Actions\CotacaoXls;

use App\Actions\CotacaoXls\CarrierNotes;
use App\Actions\CotacaoXls\CreateTariff;
use App\Actions\CotacaoXls\DuplicateTariff;
use App\Actions\CotacaoXls\ExportTariff;
use App\Actions\CotacaoXls\SaveRoute;
use App\Actions\CotacaoXls\TariffEquipment;
use App\Actions\CotacaoXls\TariffFees;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class TariffTest extends TestCase
{
    use LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente'], ['pessoa_id' => 2, 'nome' => 'Outro'], ['pessoa_id' => 3, 'nome' => 'Agente']]);
        DB::table('armador')->insert([['armador_id' => 1, 'nome' => 'MSC'], ['armador_id' => 2, 'nome' => 'Maersk']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai', 'ref_pais' => 10, 'tipo' => 'p'], ['porto_id' => 2, 'nome' => 'Santos', 'ref_pais' => 20, 'tipo' => 'p']]);
        DB::table('tipo_container')->insert([['tipo_container_id' => 6, 'nome' => '20DC'], ['tipo_container_id' => 7, 'nome' => '40HC']]);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('fin_expenses_unities')->insert(['id' => 1, 'name' => 'Container', 'acronym' => 'CNTR']);
        DB::table('fin_expenses')->insert([
            ['id' => 13, 'name' => 'Desconsolidação', 'operation_type' => 'i', 'ref_unity' => 1],
            ['id' => 30, 'name' => 'THC', 'operation_type' => 'b', 'ref_unity' => 1],
            ['id' => 31, 'name' => 'BL Fee', 'operation_type' => 'i', 'ref_unity' => 1],
        ]);
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
    }

    public function test_creates_one_route_per_carrier_with_the_equipments_and_the_reference(): void
    {
        $tariff = app(CreateTariff::class)(1, [2, 1], [7, 6], $this->user);

        $this->assertSame([1, 2], $tariff->items->pluck('armador_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([6, 7], $tariff->equipmentIds()->all());
        $this->assertSame('TAS'.str_pad((string) $tariff->getKey(), 3, '0', STR_PAD_LEFT).'-'.now()->format('y'), $tariff->referencia);
        $this->assertDatabaseCount('cotacao_xls_observacao_item', 2);
    }

    public function test_refuses_a_tariff_without_client_carrier_or_equipment(): void
    {
        foreach ([[null, [1], [6], 'Selecione o cliente.'], [1, [], [6], 'Selecione ao menos um armador.'], [1, [1], [], 'Selecione ao menos um equipamento.']] as [$client, $carriers, $equipments, $message]) {
            try {
                app(CreateTariff::class)($client, $carriers, $equipments, $this->user);
                $this->fail("Esperava: {$message}");
            } catch (DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertDatabaseCount('cotacao_xls', 0);
    }

    public function test_saving_the_destination_imports_carrier_agent_and_client_matrices_in_that_order(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);
        $route = $tariff->items->sole();
        $this->matrices();

        app(SaveRoute::class)($route, ['armador_id' => 1, 'agente_id' => 3, 'porto_origem_id' => 1, 'porto_destino_id' => 2]);

        $fees = $tariff->despesas()->get()->keyBy('despesa_id');
        // THC: o armador põe 100, o agente 150 e o cliente 200 em R$; vence o último.
        $this->assertSame([200.0, 1], [$fees[30]->valor, (int) $fees[30]->moeda_id]);
        // A matriz do armador de outra origem não entra.
        $this->assertArrayNotHasKey(31, $fees->all());
        // A desconsolidação entra sem valor, em USD.
        $this->assertSame([null, 2], [$fees[13]->valor, (int) $fees[13]->moeda_id]);
    }

    public function test_a_route_without_destination_imports_nothing(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);
        $this->matrices();

        app(SaveRoute::class)($tariff->items->sole(), ['armador_id' => 1, 'agente_id' => 3, 'porto_origem_id' => 1]);

        $this->assertDatabaseCount('cotacao_xls_armador_despesa', 0);
    }

    public function test_fees_and_equipments_are_added_once_and_removed_together(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);
        $tariff->items->sole()->update(['porto_destino_id' => 2]);
        $fees = app(TariffFees::class);

        $fees->add($tariff, 1, 31);
        $fees->add($tariff, 1, 31);
        $this->assertSame(1, $tariff->despesas()->where('despesa_id', 31)->count());

        app(TariffEquipment::class)->add($tariff, 7);
        app(TariffEquipment::class)->add($tariff, 7);
        $this->assertSame([6, 7], $tariff->equipmentIds()->all());
        $this->assertSame(2, DB::table('cotacao_xls_item_valor')->count());

        $fees->add($tariff, 1, 31);
        $this->assertSame(2, $tariff->despesas()->where('despesa_id', 31)->count());

        $fees->remove($tariff, 1, 31);
        $this->assertSame(0, $tariff->despesas()->where('despesa_id', 31)->count());

        app(TariffEquipment::class)->remove($tariff, 7);
        $this->assertSame([6], $tariff->equipmentIds()->all());
    }

    public function test_duplicating_to_a_client_with_carriers_keeps_only_theirs_and_the_fees_with_a_current_matrix(): void
    {
        $tariff = app(CreateTariff::class)(1, [1, 2], [6], $this->user);
        $tariff->items->each->update(['porto_origem_id' => 1, 'porto_destino_id' => 2]);
        DB::table('cotacao_xls_observacao_item')->where('armador_id', 1)->update(['observacao' => 'Sujeito a espaço']);
        $this->matrices();
        $fees = app(TariffFees::class);
        $fees->add($tariff, 1, 30);
        $fees->add($tariff, 1, 31);
        $fees->add($tariff, 2, 30);
        $fees->add($tariff, 1, 13);
        $fees->cell($tariff, 1, 30, 2, 6)->fill(['valor' => 999, 'profit' => 5])->save();
        $fees->cell($tariff, 1, 13, 2, 6)->fill(['moeda_id' => 1, 'valor' => 80])->save();
        DB::table('pessoa_armador')->insert(['pessoa_id' => 2, 'armador_id' => 1]);
        DB::table('fin_expenses_matrix')->where('ref_expense', 31)->update(['due_from' => now()->addMonth()->toDateString()]);

        $copy = app(DuplicateTariff::class)($tariff, $this->user, 2);

        $this->assertSame(2, (int) $copy->cliente_id);
        $this->assertSame([1], $copy->carrierIds()->all());
        $this->assertSame('Sujeito a espaço', DB::table('cotacao_xls_observacao_item')->where('cotacao_xls_id', $copy->getKey())->sole()->observacao);
        $copied = $copy->despesas()->get()->keyBy('despesa_id');
        // THC tem matriz vigente: vai e é reimportado (sem agente nem matriz do cliente 2, fica o valor do armador).
        $this->assertSame(100.0, $copied[30]->valor);
        // A matriz do BL Fee ainda não começou: não vai.
        $this->assertArrayNotHasKey(31, $copied->all());
        // A desconsolidação sem matriz não vai e é recriada com o valor do original.
        $this->assertSame([80.0, 1], [$copied[13]->valor, (int) $copied[13]->moeda_id]);
    }

    public function test_the_spreadsheet_has_the_routes_with_the_sale_and_the_fees_by_carrier(): void
    {
        $tariff = app(CreateTariff::class)(1, [1], [6], $this->user);
        $route = $tariff->items->sole();
        $route->update(['porto_origem_id' => 1, 'porto_destino_id' => 2, 'transit_time' => 30]);
        $route->valores()->update(['valor' => 1000, 'profit' => 50]);
        app(TariffFees::class)->cell($tariff, 1, 30, 2, 6)->fill(['moeda_id' => 1, 'valor' => 100, 'profit' => 20])->save();
        app(CarrierNotes::class)->save((int) $tariff->getKey(), 1, 'Sujeito a espaço');

        $sheet = app(ExportTariff::class)->build($tariff->fresh())->getActiveSheet();
        $cells = collect($sheet->toArray(null, false, false, false))->flatten()->filter()->values();

        $this->assertSame('Cotação de Frete Marítimo - Cliente', $sheet->getCell('A1')->getValue());
        $this->assertSame(['Armador', 'Origem', 'Destino', '20DC', 'Transit Time'], array_slice($sheet->rangeToArray('A5:E5')[0], 0, 5));
        $this->assertSame(['MSC', 'Shanghai', 'Santos', 'USD 1.050,00', '30 dias'], $sheet->rangeToArray('A6:E6')[0]);
        $this->assertTrue($cells->contains('THC / CNTR'));
        $this->assertTrue($cells->contains('R$ 120,00'));
        $this->assertTrue($cells->contains('Sujeito a espaço'));

        $hidden = app(ExportTariff::class)->build($tariff->fresh(), false)->getActiveSheet();
        $this->assertSame(['Shanghai', 'Santos', 'USD 1.050,00'], $hidden->rangeToArray('A6:C6')[0]);
        $this->assertFalse(collect($hidden->toArray(null, false, false, false))->flatten()->contains('Sujeito a espaço'));
    }

    /** THC no armador (100), no agente (150) e no cliente (200); BL Fee no armador só a partir de outra origem. */
    private function matrices(): void
    {
        $base = ['created_by' => 1, 'billing' => 'p', 'due_from' => now()->subMonth()->toDateString(), 'due_to' => null];
        DB::table('cmn_armador_porto')->insert(['id' => 1, 'ref_armador' => 1, 'ref_porto' => 2]);
        DB::table('fin_expenses_matrix')->insert([
            ['ref_armador_porto' => 1, 'ref_expense' => 30, 'type' => 'i', 'expense_value' => 100, 'imo_value' => 0, 'ref_currency' => 2, 'pais_origem_id' => null, ...$base],
            ['ref_armador_porto' => 1, 'ref_expense' => 31, 'type' => 'i', 'expense_value' => 50, 'imo_value' => 0, 'ref_currency' => 2, 'pais_origem_id' => 99, ...$base],
        ]);
        DB::table('matriz_despesa_pessoa')->insert([
            ['pessoa_id' => 3, 'ref_expense' => 30, 'expense_value' => 150, 'ref_currency' => 2, 'porto_id' => 2, 'impor_expor' => null, 'created_at' => now(), ...$base],
            ['pessoa_id' => 1, 'ref_expense' => 30, 'expense_value' => 200, 'ref_currency' => 1, 'porto_id' => null, 'impor_expor' => 'i', 'created_at' => now(), ...$base],
        ]);
    }
}
