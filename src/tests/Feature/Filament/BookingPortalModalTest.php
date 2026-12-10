<?php

namespace Tests\Feature\Filament;

use App\Actions\Portal\PortalEvents;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Filament\Resources\Embarques\RelationManagers\TrackingRelationManager;
use App\Models\Embarque;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsPortalBookings;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingPortalModalTest extends TestCase
{
    use BuildsPortalBookings, LegacySchema;

    public function test_the_portal_button_shows_only_for_a_booking_the_portal_can_consult_and_counts_the_unread_events(): void
    {
        $this->actingAs($this->user());
        $off = $this->portalBooking(['integracao_portal' => 0]);
        $on = $this->portalBooking();
        $this->event($on, 'a', 'GTIN');
        $this->event($on, 'b', 'ISSU', 'SHIPMENT');

        $this->tab($off)->assertActionHidden(TestAction::make('portal')->table());
        $this->tab($on)->assertActionVisible(TestAction::make('portal')->table())->assertSee('Portal Integrador');
        $this->assertSame(1, app(PortalEvents::class)->unreadCounts([$on->getKey()])[$on->getKey()]);
    }

    public function test_consulting_from_the_modal_integrates_the_booking_and_lists_the_events(): void
    {
        $this->actingAs($this->user());
        $this->integrator();
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response([['eventID' => 'e1', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'equipmentReference' => 'ABCD1234567', 'eventDateTime' => '2026-12-01T10:00:00Z', 'eventLocation' => ['locationName' => 'Santos']]])]);
        $booking = $this->portalBooking();

        $this->tab($booking)
            ->callAction([TestAction::make('portal')->table(), TestAction::make('portalConsultar')])
            ->assertNotified('Consulta concluída. 1 evento(s) novo(s).');

        $this->assertDatabaseHas('embarque', ['embarque_id' => $booking->getKey(), 'integracao_portal_enviado' => 1]);
        $this->tab($this->portalBooking())->mountAction(TestAction::make('portal')->table())->assertMountedActionModalSee('Esta reserva ainda não foi integrada');
        $this->tab($booking->fresh())->mountAction(TestAction::make('portal')->table())->assertMountedActionModalSee(['ABCD1234567', 'Gate in', 'Santos']);
    }

    public function test_a_failed_consultation_is_shown_as_a_notification(): void
    {
        $this->actingAs($this->user());
        $this->integrator();
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response(['message' => 'Boom'], 500)]);

        $this->tab($this->portalBooking())
            ->callAction([TestAction::make('portal')->table(), TestAction::make('portalConsultar')])
            ->assertNotified('Boom (HTTP 500)');
    }

    public function test_marking_read_changes_the_selected_events_or_all_when_none_is_selected(): void
    {
        $this->actingAs($this->user());
        $booking = $this->portalBooking(booking: ['integracao_portal_enviado' => 1]);
        [$one, $two, $three] = [$this->event($booking, 'a', 'GTIN'), $this->event($booking, 'b', 'GTOT'), $this->event($booking, 'c', 'LOAD')];
        $tab = $this->tab($booking);

        $tab->set('portalSelected', [(string) $one])->callAction([TestAction::make('portal')->table(), TestAction::make('portalMarcarLidos')])->assertNotified('1 evento(s) marcado(s) como lido(s).');
        $this->assertSame([$two, $three], DB::table('integracao_portal_evento')->where('lido', 0)->orderBy('integracao_portal_evento_id')->pluck('integracao_portal_evento_id')->map(fn ($id) => (int) $id)->all());

        $this->tab($booking)->callAction([TestAction::make('portal')->table(), TestAction::make('portalMarcarLidos')])->assertNotified('2 evento(s) marcado(s) como lido(s).');
        $this->assertSame(0, DB::table('integracao_portal_evento')->where('lido', 0)->count());
    }

    public function test_copying_events_opens_the_new_message_with_their_text_and_marks_them_read(): void
    {
        $this->actingAs($this->user());
        $booking = $this->portalBooking(booking: ['integracao_portal_enviado' => 1]);
        $one = $this->event($booking, 'a', 'GTIN');
        $two = $this->event($booking, 'b', 'GTOT');
        $three = $this->event($booking, 'c', 'LOAD');

        $tab = $this->tab($booking)->set('portalSelected', [(string) $two, (string) $one]);
        $tab->callAction([TestAction::make('portal')->table(), TestAction::make('portalCopiar')], ['mark_read' => true])
            ->assertActionMounted(TestAction::make('create')->table())
            ->assertActionDataSet(['descr' => "Texto a\n\nTexto b"]);

        $this->assertSame([$three], DB::table('integracao_portal_evento')->where('lido', 0)->pluck('integracao_portal_evento_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_copying_without_a_selection_only_warns(): void
    {
        $this->actingAs($this->user());
        $booking = $this->portalBooking(booking: ['integracao_portal_enviado' => 1]);
        $this->event($booking, 'a', 'GTIN');

        $this->tab($booking)
            ->callAction([TestAction::make('portal')->table(), TestAction::make('portalCopiar')], ['mark_read' => true])
            ->assertNotified('Selecione ao menos um evento.');

        $this->assertSame(1, DB::table('integracao_portal_evento')->where('lido', 0)->count());
    }

    private function tab(Embarque $booking): Testable
    {
        return Livewire::test(TrackingRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class]);
    }

    private function event(Embarque $booking, string $id, string $code, string $type = 'EQUIPMENT'): int
    {
        $payload = ['eventID' => $id, 'eventType' => $type, 'eventCode' => $code];

        return DB::table('integracao_portal_evento')->insertGetId([
            'embarque_id' => $booking->getKey(), 'deduplication_key' => $id, 'event_type' => $type, 'descricao' => 'Texto '.$id,
            'payload' => json_encode($payload), 'lido' => 0, 'created_at' => '2026-12-01', 'event_datetime' => '2026-12-0'.(ord($id) - 96).' 10:00:00',
        ]);
    }

    private function user(): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking']));
    }
}
