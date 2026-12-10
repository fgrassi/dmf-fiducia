<?php

namespace Tests\Feature\Actions\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPortalBookings;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PortalWebhookTest extends TestCase
{
    use BuildsPortalBookings, LegacySchema;

    public function test_a_signed_callback_stores_the_events_of_the_booking_found_by_booking_and_scac(): void
    {
        $this->integrator();
        $booking = $this->portalBooking(booking: ['booking' => 'MAEU123']);
        $this->portalBooking(booking: ['booking' => 'MAEU123'], carrier: ['scac' => 'HLCU']);
        $payload = ['carrierCode' => 'maeu', 'referenceType' => 'carrierBookingReference', 'referenceValue' => ' MAEU123 ', 'events' => [['eventID' => 'e1', 'eventCode' => 'GTIN', 'eventType' => 'EQUIPMENT'], 'lixo']];

        $this->postCallback($payload)->assertOk()->assertExactJson(['ok' => true, 'embarque_id' => $booking->getKey(), 'created' => 1]);
        $this->postCallback($payload)->assertOk()->assertJsonPath('created', 0);

        $this->assertSame(1, DB::table('integracao_portal_evento')->where('embarque_id', $booking->getKey())->count());
        $this->assertDatabaseHas('embarque', ['embarque_id' => $booking->getKey(), 'integracao_portal_enviado' => 1]);
    }

    public function test_the_callback_is_refused_without_a_valid_signature_or_secret(): void
    {
        $this->integrator();
        $body = json_encode(['carrierCode' => 'MAEU', 'referenceValue' => 'X']);

        $this->call('POST', '/api/integracao/webhook', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=errada'], content: $body)->assertUnauthorized();
        $this->call('POST', '/api/integracao/webhook', server: ['CONTENT_TYPE' => 'application/json'], content: $body)->assertUnauthorized();

        config(['services.integrator.webhook_secret' => '']);
        $this->postCallback(['carrierCode' => 'MAEU', 'referenceValue' => 'X'])->assertStatus(503);
    }

    public function test_the_callback_rejects_a_bad_body_event_or_payload(): void
    {
        $this->integrator();

        $this->postCallback('não é json', raw: true)->assertStatus(400)->assertJson(['message' => 'Invalid JSON']);
        $this->postCallback(['carrierCode' => 'MAEU', 'referenceValue' => 'X'], event: 'tracking.other')->assertStatus(400)->assertJson(['message' => 'Unsupported event']);
        $this->postCallback(['carrierCode' => 'MAEU'])->assertStatus(422)->assertJson(['message' => 'Payload sem carrierCode ou referenceValue.']);
        $this->postCallback(['carrierCode' => 'MAEU', 'referenceValue' => 'X', 'referenceType' => 'equipmentReference'])->assertStatus(422)->assertJson(['message' => 'Somente carrierBookingReference é suportado.']);
    }

    public function test_the_callback_for_an_unknown_booking_is_not_found(): void
    {
        $this->integrator();
        $this->portalBooking(booking: ['booking' => 'MAEU123']);

        $this->postCallback(['carrierCode' => 'HLCU', 'referenceValue' => 'MAEU123', 'events' => [['eventID' => 'e1']]])->assertNotFound();

        $this->assertDatabaseCount('integracao_portal_evento', 0);
    }

    /** @param  array<string, mixed>|string  $payload */
    private function postCallback(array|string $payload, bool $raw = false, string $event = 'tracking.events.created'): TestResponse
    {
        $body = $raw ? $payload : json_encode($payload);
        $secret = (string) config('services.integrator.webhook_secret') ?: 'whsec';

        return $this->call('POST', '/api/integracao/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $secret),
            'HTTP_X_WEBHOOK_EVENT' => $event,
        ], content: $body);
    }
}
