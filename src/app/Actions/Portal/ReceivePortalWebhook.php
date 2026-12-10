<?php

namespace App\Actions\Portal;

use InvalidArgumentException;

/**
 * api/integracao/webhook (legado), callback tracking.events.created do Portal Integrador: grava os eventos da reserva achada pelo
 * booking e pelo SCAC do armador.
 */
class ReceivePortalWebhook
{
    public function __construct(private PortalEvents $events) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return ?array{embarque_id: int, created: int} null quando nenhuma reserva tem esse booking e SCAC
     *
     * @throws InvalidArgumentException payload incompleto ou de referência não suportada
     */
    public function __invoke(array $payload): ?array
    {
        $scac = strtoupper(trim((string) ($payload['carrierCode'] ?? '')));
        $reference = trim((string) ($payload['referenceValue'] ?? ''));

        if ($scac === '' || $reference === '') {
            throw new InvalidArgumentException('Payload sem carrierCode ou referenceValue.');
        }

        if (! empty($payload['referenceType']) && $payload['referenceType'] !== 'carrierBookingReference') {
            throw new InvalidArgumentException('Somente carrierBookingReference é suportado.');
        }

        $booking = $this->events->findBooking($reference, $scac);

        if (! $booking) {
            return null;
        }

        $this->events->markConsulted($booking);

        return [
            'embarque_id' => (int) $booking->getKey(),
            'created' => $this->events->upsert($booking->getKey(), is_array($payload['events'] ?? null) ? $payload['events'] : []),
        ];
    }
}
