<?php

namespace Tests\Feature\Filament;

use App\Actions\Seguro\AllowInsuranceCharge;
use App\Filament\Resources\Embarques\Pages\ListSeguros;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class InsuranceBookingTest extends TestCase
{
    use LegacySchema;

    public function test_insurance_list_searches_by_party_and_filters_by_period_and_request_date(): void
    {
        $this->actingAs($this->user('booking'));
        $this->travelTo('2026-11-18');
        $acme = DB::table('pessoa')->insertGetId(['nome' => 'ACME']);
        $today = $this->booking(['booking' => 'SEG-HOJE', 'tipo_embarque' => 's', 'data_topo' => '2026-11-18', 'pessoa_id_cliente' => $acme]);
        $week = $this->booking(['booking' => 'SEG-SEMANA', 'tipo_embarque' => 's', 'data_topo' => '2026-11-16']);
        $old = $this->booking(['booking' => 'SEG-ANTIGO', 'tipo_embarque' => 's', 'data_topo' => '2026-10-02']);

        Livewire::test(ListSeguros::class)
            ->assertCanSeeTableRecords([$today, $week, $old])
            ->searchTable('ACME')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$week, $old])
            ->searchTable('')
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$week, $old])
            ->filterTable('exibir', 'semana')
            ->assertCanSeeTableRecords([$today, $week])
            ->assertCanNotSeeTableRecords([$old])
            ->removeTableFilter('exibir')
            ->filterTable('data_topo', ['data_topo' => '2026-10-02'])
            ->assertCanSeeTableRecords([$old])
            ->assertCanNotSeeTableRecords([$today, $week]);
    }

    public function test_allow_charge_action_enables_the_insurance_and_then_disappears(): void
    {
        $this->actingAs($this->user('booking'));
        $insurance = $this->booking(['tipo_embarque' => 's']);
        $this->confirmation($insurance);

        Livewire::test(ViewEmbarque::class, ['record' => $insurance->getKey()])
            ->assertActionVisible('permitirCobranca')
            ->callAction('permitirCobranca')
            ->assertActionHidden('permitirCobranca')
            ->assertSee('Habilitada');

        $this->assertSame(1, (int) DB::table('insurance_confirmation')->value('control'));
    }

    public function test_allow_charge_action_is_hidden_on_other_types_and_without_insurance_data(): void
    {
        $this->actingAs($this->user('booking'));
        $sea = $this->booking(['tipo_embarque' => 'm']);
        $this->confirmation($sea);
        $withoutData = $this->booking(['tipo_embarque' => 's']);

        Livewire::test(ViewEmbarque::class, ['record' => $sea->getKey()])->assertActionHidden('permitirCobranca');
        Livewire::test(ViewEmbarque::class, ['record' => $withoutData->getKey()])->assertActionHidden('permitirCobranca');

        $this->expectException(DomainException::class);
        app(AllowInsuranceCharge::class)($withoutData);
    }

    /** @param  array<string, mixed>  $attributes */
    private function confirmation(Embarque $booking, array $attributes = []): void
    {
        DB::table('insurance_confirmation')->insert($attributes + ['ref_embarque' => $booking->getKey(), 'control' => 0, 'created_by' => 1]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['booking' => 'BKG'.random_int(1000, 9999), 'tipo_embarque' => 'm', 'cliente_id' => 1]));
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
