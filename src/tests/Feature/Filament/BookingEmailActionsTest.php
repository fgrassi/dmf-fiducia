<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingEmailActionsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }

    public function test_the_buttons_follow_the_operation_and_warn_what_is_missing(): void
    {
        $import = DB::table('embarque')->insertGetId(['booking' => 'IMP', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1]);

        Livewire::test(ViewEmbarque::class, ['record' => $import])
            ->assertActionVisible('bookingMade')
            ->assertActionHidden('deadlineUpdate')
            ->callAction('bookingMade')
            ->assertNotified('É necessário informar: Navio, ETD, ETA, Porto de Origem, Porto de Destino.');

        $this->assertDatabaseCount('transborda', 0);
    }
}
