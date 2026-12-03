<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ReportSchedules\Pages\ManageReportSchedules;
use App\Filament\Resources\ReportSchedules\ReportScheduleResource;
use App\Models\EnviaReserva;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ReportScheduleResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Zeta Ltda'], ['pessoa_id' => 2, 'nome' => 'Alfa SA']]);
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'relatorio'])));
    }

    public function test_schedules_with_the_hour_on_the_sending_time(): void
    {
        Livewire::test(ManageReportSchedules::class)
            ->callAction('create', ['cliente_id' => 1, 'tipo_cliente' => 'exportador', 'diadasemana' => 3, 'hora_envio' => 8])
            ->assertHasNoFormErrors();

        $schedule = EnviaReserva::sole();
        $this->assertSame([1, 'exportador', '3', today()->format('Y-m-d').' 08:00:00'], [(int) $schedule->cliente_id, $schedule->tipo_cliente, (string) $schedule->diadasemana, $schedule->horario_envio]);
        $this->assertNotSame('0000-00-00 00:00:00', $schedule->horario_gravou);
    }

    public function test_lists_by_client_name_filters_by_weekday_and_deletes(): void
    {
        $zeta = EnviaReserva::create(['cliente_id' => 1, 'tipo_cliente' => 'importador', 'diadasemana' => '1', 'horario_envio' => '2020-01-01 07:00:00']);
        $alfa = EnviaReserva::create(['cliente_id' => 2, 'tipo_cliente' => 'importador', 'diadasemana' => '5', 'horario_envio' => '2020-01-01 18:00:00']);

        Livewire::test(ManageReportSchedules::class)
            ->assertCanSeeTableRecords([$alfa, $zeta], inOrder: true)
            ->assertSee('18h, sexta-feira')
            ->filterTable('diadasemana', 1)
            ->assertCanSeeTableRecords([$zeta])
            ->assertCanNotSeeTableRecords([$alfa])
            ->callAction(TestAction::make('delete')->table($zeta));

        $this->assertModelMissing($zeta);
    }

    public function test_needs_the_report_credential(): void
    {
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));

        $this->assertFalse(ReportScheduleResource::canAccess());
    }
}
