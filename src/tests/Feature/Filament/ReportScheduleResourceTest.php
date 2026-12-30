<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ReportSchedules\Pages\ManageReportSchedules;
use App\Models\EnviaReserva;
use App\Models\User;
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
}
