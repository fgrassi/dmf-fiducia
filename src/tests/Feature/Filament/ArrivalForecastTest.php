<?php

namespace Tests\Feature\Filament;

use App\Actions\Financeiro\ArrivalForecastReport;
use App\Filament\Livewire\ReportSectionTable;
use App\Filament\Pages\Financeiro\Relatorios\ArrivalForecast;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ArrivalForecastTest extends TestCase
{
    use LegacySchema;

    public function test_without_dates_nothing_is_queried(): void
    {
        $this->sea();

        $this->assertSame(['sea' => [], 'other' => []], app(ArrivalForecastReport::class)('i', null, null));
    }

    public function test_non_sea_booking_has_a_single_group_titled_by_the_house_bl(): void
    {
        DB::table('embarque')->insert(['embarque_id' => 9, 'booking' => 'AIR1', 'impor_expor' => 'i', 'tipo_embarque' => 'a', 'finalizado' => 'n', 'chegada_prevista' => '2026-11-05', 'house_bl' => 'HAWB9', 'peso_cotacao' => 80, 'volume_cotacao' => 0.6]);
        DB::table('fin_expenses_unities')->insert(['id' => 3, 'name' => 'W/M', 'acronym' => 'W/M']);
        DB::table('fin_expenses')->insert(['id' => 20, 'name' => 'FRETE', 'ref_unity' => 3]);
        DB::table('fin_expenses_values')->insert(['ref_expense' => 20, 'ref_embarque' => 9, 'buying_rate' => 2, 'ref_currency_br' => 1, 'billing' => 'p']);

        $report = app(ArrivalForecastReport::class)('i', '2026-11-01', null);

        $this->assertSame([], $report['sea']);
        $this->assertSame('HAWB9', $report['other'][0]['groups'][0]['title']);
        // volume 0,6 ÷ 0,006 = 100 kg tarifáveis (maior que o peso de 80)
        $this->assertEqualsWithDelta(200.0, $report['other'][0]['groups'][0]['expenses'][0]['converted'], 0.001);
    }

    public function test_page_asks_for_the_period_then_lists_the_booking(): void
    {
        $this->actingAs($this->user('financial', 'manager'));
        $this->sea();

        Livewire::test(ArrivalForecast::class)
            ->assertSee('Informe o período')
            ->fillForm(['tipo' => 'i', 'data_ini' => '2026-11-01', 'data_fim' => '2026-11-30'])
            ->call('send')
            ->assertSeeLivewire(ReportSectionTable::class);

        $filters = ['tipo' => 'i', 'data_ini' => '2026-11-01', 'data_fim' => '2026-11-30'];
        $section = fn (string $name) => Livewire::test(ReportSectionTable::class, ['page' => ArrivalForecast::class, 'section' => $name, 'filters' => $filters]);

        $section('booking0')->assertSee(['IMP1(1)', 'Armador', 'BL-1', 'THC/CTN', '1.020,00', 'Total', '1.040,00', 'Abrir embarque']);
        $section('totals')->assertSee(['Total geral', '1.040,00']);
    }

    public function test_page_says_when_no_booking_matches(): void
    {
        $this->actingAs($this->user('financial', 'manager'));

        Livewire::test(ArrivalForecast::class)
            ->fillForm(['tipo' => 'i', 'data_ini' => '2026-11-01', 'data_fim' => '2026-11-30'])
            ->call('send')
            ->assertSee('Nenhum embarque encontrado para o filtro informado.')
            ->assertDontSeeLivewire(ReportSectionTable::class);
    }

    /** IMPO marítima com chegada em 12/11, um BL com dois containers e quatro despesas (uma em dólar). */
    private function sea(): void
    {
        DB::table('embarque')->insert(['embarque_id' => 1, 'booking' => 'IMP1', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'chegada_prevista' => '2026-11-12', 'navio_id' => 5]);
        DB::table('bl')->insert(['bl_id' => 1, 'embarque_id' => 1, 'bl' => 'BL-1', 'mbl_number' => 'MBL1']);
        DB::table('container')->insert([
            ['bl_id' => 1, 'tipo_container_id' => 1, 'numero' => 'AAAU1', 'volume' => '10'],
            ['bl_id' => 1, 'tipo_container_id' => 1, 'numero' => 'BBBU2', 'volume' => '10'],
        ]);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'BRL', 'symbol' => 'R$'], ['id' => 2, 'name' => 'USD', 'symbol' => '$']]);
        DB::table('fin_currencies_rates')->insert(['id' => 1, 'name' => 'USD', 'ref_currency' => 2]);
        DB::table('fin_default_rates')->insert(['ref_currency_rate' => 1, 'default_tax' => 2]);
        DB::table('fin_currencies_rates_values')->insert(['ref_currency_rate' => 1, 'rate' => 5, 'created_by' => 1, 'rate_date' => '2026-11-10']);
        DB::table('fin_expenses_unities')->insert([['id' => 1, 'name' => 'BL', 'acronym' => 'BL'], ['id' => 2, 'name' => 'Container', 'acronym' => 'CTN']]);
        DB::table('fin_expenses')->insert([
            ['id' => 10, 'name' => 'THC', 'ref_unity' => 2],
            ['id' => 11, 'name' => 'DOC', 'ref_unity' => 1],
            ['id' => 192, 'name' => 'DESCONTO', 'ref_unity' => 1],
        ]);
        DB::table('fin_expenses_values')->insert([
            ['ref_expense' => 10, 'ref_embarque' => 1, 'buying_rate' => 100, 'ref_currency_br' => 2, 'billing' => 'p', 'br_min' => null],
            ['ref_expense' => 11, 'ref_embarque' => 1, 'buying_rate' => 10, 'ref_currency_br' => 1, 'billing' => 'p', 'br_min' => 50],
            ['ref_expense' => 192, 'ref_embarque' => 1, 'buying_rate' => 30, 'ref_currency_br' => 1, 'billing' => 'p', 'br_min' => null],
        ]);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
