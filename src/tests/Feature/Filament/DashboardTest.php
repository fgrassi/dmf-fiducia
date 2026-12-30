<?php

namespace Tests\Feature\Filament;

use App\Filament\Livewire\Birthdays;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Widgets\BookingsByModal;
use App\Filament\Widgets\BookingsPerMonth;
use App\Filament\Widgets\FinanceStats;
use App\Filament\Widgets\NextMovements;
use App\Filament\Widgets\OperationStats;
use App\Filament\Widgets\OverdueCharges;
use App\Filament\Widgets\TopClients;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use LegacySchema;

    public function test_birthdays_list_the_active_staff_of_the_year_in_month_and_day_order(): void
    {
        $this->actingAs($viewer = $this->user('booking'));
        DB::table('pessoa_usuario')->insert(['usuario_id' => $viewer->getKey(), 'pessoa_id' => 2]);
        $person = fn (string $name, string $birthday, array $extra = [], int $company = 2) => tap(
            DB::table('usuario')->insertGetId($extra + ['nome' => $name, 'login' => $name, 'senha' => 'x', 'status' => 1, 'aniversario' => $birthday, 'fone' => '(51) 3717-1234']),
            fn (int $id) => DB::table('pessoa_usuario')->insert(['usuario_id' => $id, 'pessoa_id' => $company]),
        );
        $this->travelTo('2026-06-15');
        $month = '06';
        $person('LATE PERSON', "1990-{$month}-28");
        $person('EARLY PERSON', "1985-{$month}-01");
        $person('JANUARY PERSON', '1990-01-31');
        $person('DECEMBER PERSON', '1990-12-02');
        $person('INACTIVE', "1990-{$month}-05", ['status' => 0]);
        $person('OUTSIDER', "1990-{$month}-06", [], 99);

        Livewire::test(Birthdays::class)
            ->mountAction('birthdays')
            ->assertSeeInOrder(['January Person', 'Early Person', '1234', 'Late Person', 'December Person'])
            ->assertDontSee(['Inactive', 'Outsider']);
    }

    public function test_birthday_popup_opens_once_per_login_and_congratulates_the_birthday_user(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $viewer = $this->user();
        DB::table('pessoa_usuario')->insert(['pessoa_id' => 2, 'usuario_id' => $viewer->getKey()]);
        $this->actingAs($viewer);

        Livewire::test(Birthdays::class)->call('greet')->assertActionNotMounted();

        $colleague = DB::table('usuario')->insertGetId(['nome' => 'MARIA SOUZA', 'login' => 'maria', 'senha' => 'x', 'status' => 1, 'aniversario' => '1985-06-15']);
        DB::table('pessoa_usuario')->insert(['pessoa_id' => 2, 'usuario_id' => $colleague]);

        $popup = Livewire::test(Birthdays::class)->call('greet')->assertActionMounted('birthdayGreeting')->instance()->getMountedAction();
        $this->assertSame('Aniversário hoje', $popup->getModalHeading());
        $this->assertSame('Hoje é aniversário de Maria Souza.', $popup->getModalDescription());
        Livewire::test(Birthdays::class)->call('greet')->assertActionNotMounted();

        session()->flush();
        DB::table('usuario')->where('usuario_id', $viewer->getKey())->update(['aniversario' => '1990-06-15']);

        $popup = Livewire::test(Birthdays::class)->call('greet')->assertActionMounted('birthdayGreeting')->instance()->getMountedAction();
        $this->assertStringStartsWith('Parabéns, ', $popup->getModalHeading());
        $this->assertStringEndsWith('Hoje também é aniversário de Maria Souza.', $popup->getModalDescription());
    }

    public function test_widgets_state_the_dates_they_cover(): void
    {
        $this->actingAs($this->user('booking', 'financial'));
        $today = today()->format('d/m/Y');

        Livewire::test(NextMovements::class)->assertSee("A partir de {$today}");
        Livewire::test(OverdueCharges::class)->assertSee("vencidas antes de {$today}");
        $this->assertStringContainsString('desde 01/01/2026', $this->widgetData(OperationStats::class, 'getDescription'));
        $this->assertStringContainsString("antes de {$today}", $this->widgetData(FinanceStats::class, 'getDescription'));
        $this->assertStringContainsString('a '.today()->format('m/Y'), $this->widgetData(BookingsPerMonth::class, 'getDescription'));
        $this->assertStringContainsString("a {$today}", $this->widgetData(BookingsByModal::class, 'getDescription'));
    }

    public function test_import_only_and_export_only_users_see_only_their_operation(): void
    {
        $this->booking(['booking' => 'IMP', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'saida_prevista' => today()->addDay()->toDateString()]);
        $this->booking(['booking' => 'EXP', 'impor_expor' => 'e', 'tipo_embarque' => 'a', 'saida_prevista' => today()->addDay()->toDateString()]);

        foreach (['import' => ['Importação', 'Exportação', 'IMP', 'impo'], 'export' => ['Exportação', 'Importação', 'EXP', 'expo']] as $credential => [$seen, $hidden, $booking, $tab]) {
            $this->actingAs($this->user('booking', $credential));

            $stats = collect($this->widgetData(OperationStats::class, 'getStats'))->keyBy(fn ($stat) => $stat->getLabel());
            $this->assertSame('1', $stats['Reservas abertas']->getValue());
            $this->assertStringContainsString(mb_strtolower($seen), $stats['Reservas abertas']->getDescription());
            $this->assertStringNotContainsString(mb_strtolower($hidden), $stats['Reservas abertas']->getDescription());
            $this->assertSame($tab, $this->queryOf($stats['Saídas em 7 dias']->getUrl())['tab']);

            $this->assertSame([$seen], array_column($this->widgetData(BookingsPerMonth::class, 'getData')['datasets'], 'label'));
            $this->assertSame(1, array_sum($this->widgetData(BookingsByModal::class, 'getData')['datasets'][0]['data']));
            Livewire::test(NextMovements::class)->assertCountTableRecords(1)->assertSee($booking);
            $this->get('/admin')->assertSee('só '.mb_strtolower($seen === 'Importação' ? 'importação' : 'exportação'));
        }

        foreach ([['booking', 'import', 'export'], ['booking'], ['booking', 'admin']] as $credentials) {
            $this->actingAs($this->user(...$credentials));

            $this->assertSame('2', $this->widgetData(OperationStats::class, 'getStats')[0]->getValue());
            $this->assertCount(2, $this->widgetData(BookingsPerMonth::class, 'getData')['datasets']);
            $this->assertArrayNotHasKey('tab', $this->queryOf($this->widgetData(OperationStats::class, 'getStats')[2]->getUrl()));
        }
    }

    public function test_month_rankings_count_the_non_canceled_bookings_of_the_month_by_client(): void
    {
        $this->actingAs($this->user('booking'));
        $this->travelTo('2026-06-15');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'ACME'], ['pessoa_id' => 2, 'nome' => 'GLOBEX']]);
        DB::table('vendedor')->insert([['vendedor_id' => 1, 'nome' => 'MARIA'], ['vendedor_id' => 2, 'nome' => 'JOAO']]);
        $this->booking(['cliente_id' => 2, 'vendedor_id' => 2]);
        $this->booking(['cliente_id' => 1, 'vendedor_id' => 1]);
        $this->booking(['cliente_id' => 1, 'vendedor_id' => 1]);
        $this->booking(['cliente_id' => 1, 'vendedor_id' => null]);
        $this->booking(['cliente_id' => 2, 'vendedor_id' => 2, 'finalizado' => 'c']);
        $this->booking(['cliente_id' => 2, 'vendedor_id' => 2, 'data_topo' => '2026-05-30 10:00:00']);

        Livewire::test(TopClients::class)->assertSeeInOrder(['ACME', '3', 'GLOBEX', '1']);
    }

    public function test_finance_cards_and_overdue_table_open_lists_with_the_same_records(): void
    {
        $this->actingAs($this->user('financial'));
        $this->charge(['total_value' => 1000, 'due_date' => today()->subDays(3)->toDateString()]);
        $this->charge(['total_value' => 500, 'due_date' => today()->addDays(3)->toDateString()]);
        $this->charge(['total_value' => 300, 'due_date' => '0000-00-00']);
        $this->charge(['total_value' => 200, 'created_at' => '2025-06-01', 'due_date' => '2025-07-01']);
        $this->charge(['total_value' => 800, 'status' => 1, 'received_value' => 800, 'payment_date' => today()->toDateString(), 'due_date' => today()->subDays(9)->toDateString()]);

        $urls = collect($this->widgetData(FinanceStats::class, 'getStats'))->keyBy(fn ($stat) => $stat->getLabel())->map(fn ($stat) => $stat->getUrl());
        $open = fn (string $label) => Livewire::withQueryParams($this->queryOf($urls[$label]))->test(ListCharges::class);

        $open('A receber')->assertCountTableRecords(3);
        $open('Vencidas')->assertCountTableRecords(1);
        $open('Recebido no mês')->assertCountTableRecords(1);

        $table = Livewire::test(OverdueCharges::class);
        $this->assertSame($urls['Vencidas'], $table->instance()->getTable()->getHeaderActions()[0]->getUrl());
    }

    /** @return array<string, mixed> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /** Os widgets expõem os dados em métodos protected: chama no contexto do próprio widget. */
    private function widgetData(string $widget, string $method): mixed
    {
        return (fn () => $this->{$method}())->call(app($widget));
    }

    private function booking(array $attributes): void
    {
        DB::table('embarque')->insert($attributes + ['finalizado' => 'n', 'tipo_embarque' => 'm', 'impor_expor' => 'i', 'cliente_id' => 1, 'data_topo' => now()->toDateTimeString()]);
    }

    private function charge(array $attributes): void
    {
        DB::table('fin_charges')->insert($attributes + ['ref_type' => 1, 'ref_booking' => 1, 'status' => 0, 'created_at' => today()->toDateString()]);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
