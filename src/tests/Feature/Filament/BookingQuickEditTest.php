<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\Embarque;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingQuickEditTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }

    public function test_edits_only_the_clicked_field_without_opening_the_edit_page(): void
    {
        $booking = $this->booking('m');

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->mountAction(TestAction::make('editar_invoice')->schemaComponent('invoice', schema: 'infolist'))
            ->assertSchemaStateSet(['invoice' => 'INV1'])
            ->setActionData(['invoice' => 'INV2'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(['INV2', null], [$booking->fresh()->invoice, $booking->fresh()->via]);
    }

    public function test_the_air_booking_has_no_pencil(): void
    {
        Livewire::test(ViewEmbarque::class, ['record' => $this->booking('a')->getKey()])
            ->assertActionDoesNotExist(TestAction::make('editar_invoice')->schemaComponent('invoice', schema: 'infolist'));
    }

    private function booking(string $mode): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG', 'impor_expor' => 'i', 'tipo_embarque' => $mode, 'invoice' => 'INV1']));
    }
}
