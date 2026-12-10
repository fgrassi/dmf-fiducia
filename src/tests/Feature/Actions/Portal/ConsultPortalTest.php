<?php

namespace Tests\Feature\Actions\Portal;

use App\Actions\Portal\ConsultPortal;
use App\Models\IntegracaoPortalEvento;
use DomainException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsPortalBookings;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ConsultPortalTest extends TestCase
{
    use BuildsPortalBookings, LegacySchema;

    public function test_consulting_stores_the_events_once_and_marks_the_booking_as_sent(): void
    {
        $this->integrator();
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response([
            ['eventID' => 'e1', 'eventType' => 'TRANSPORT', 'eventCode' => 'DEPA', 'eventDateTime' => '2026-12-01T10:00:00-03:00', 'translation' => ['description' => 'Partida do navio']],
            ['eventID' => 'e1', 'eventType' => 'TRANSPORT', 'eventCode' => 'DEPA', 'eventDateTime' => '2026-12-01T10:00:00-03:00'],
            ['eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'eventDateTime' => '2026-12-02T08:00:00-03:00', 'equipmentReference' => 'ABCD1234567'],
        ])]);
        $booking = $this->portalBooking(booking: ['booking' => 'MAEU123']);

        $first = app(ConsultPortal::class)($booking);
        $second = app(ConsultPortal::class)($booking);

        $this->assertSame(2, $first['count']);
        $this->assertSame(0, $second['count']);
        $this->assertSame(2, IntegracaoPortalEvento::where('embarque_id', $booking->getKey())->count());
        $this->assertDatabaseHas('integracao_portal_evento', ['embarque_id' => $booking->getKey(), 'descricao' => 'Partida do navio', 'event_type' => 'TRANSPORT', 'lido' => 0]);
        $this->assertDatabaseHas('integracao_portal_evento', ['embarque_id' => $booking->getKey(), 'descricao' => 'EQUIPMENT — GTIN — ABCD1234567']);
        $this->assertDatabaseHas('embarque', ['embarque_id' => $booking->getKey(), 'integracao_portal_enviado' => 1]);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request['carrierCode'] === 'MAEU' && $request['carrierBookingReference'] === 'MAEU123' && $request['force'] === '1'
            && $request->hasHeader('X-Client-Id', 'id1') && $request->hasHeader('X-Client-Secret', 'sec1')
            && $request->hasHeader('X-Webhook-Url', 'https://app.test/api/integracao/webhook') && $request->hasHeader('X-Webhook-Secret', 'whsec'));
    }

    public function test_the_callback_url_comes_from_the_settings_never_from_the_request_host(): void
    {
        $this->integrator();
        config(['services.integrator.webhook_url' => null, 'app.url' => 'https://sas.example/']);
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response([])]);

        $this->withHeader('Host', 'atacante.test');
        app(ConsultPortal::class)($this->portalBooking());

        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Webhook-Url', 'https://sas.example/api/integracao/webhook'));
    }

    public function test_a_read_event_stays_read_when_the_portal_sends_it_again(): void
    {
        $this->integrator();
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response([['eventID' => 'e1', 'eventCode' => 'GTIN', 'eventType' => 'EQUIPMENT']])]);
        $booking = $this->portalBooking();
        app(ConsultPortal::class)($booking);
        IntegracaoPortalEvento::query()->update(['lido' => 1, 'descricao' => 'antiga']);

        app(ConsultPortal::class)($booking);

        $this->assertDatabaseHas('integracao_portal_evento', ['lido' => 1, 'descricao' => 'EQUIPMENT — GTIN']);
    }

    public function test_the_integrator_error_becomes_a_message_for_the_user(): void
    {
        $this->integrator();
        Http::preventStrayRequests();
        Http::fake(['integrator.test/api/v2/events*' => Http::response(['message' => 'Carrier is inactive in the integrator'], 422)]);

        $this->expectExceptionObject(new DomainException('Armador MAEU não está ativo no Portal Integrador. Ative o armador no painel do integrador. (HTTP 422)'));

        app(ConsultPortal::class)($this->portalBooking());
    }

    public function test_a_booking_that_cannot_be_consulted_does_not_reach_the_portal(): void
    {
        $this->integrator();
        Http::preventStrayRequests();

        $this->expectExceptionObject(new DomainException('Armador não habilitado para integração com o portal.'));

        try {
            app(ConsultPortal::class)($this->portalBooking(['integracao_portal' => 0]));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_the_consultation_needs_the_integrator_settings(): void
    {
        config(['services.integrator.url' => null]);
        Http::preventStrayRequests();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Configuração do Portal Integrador incompleta');

        app(ConsultPortal::class)($this->portalBooking());
    }
}
