<?php

namespace Tests\Feature\Filament;

use App\Actions\Financeiro\SiscoservPaymentsReport;
use App\Filament\Pages\Financeiro\Consultas\SiscoservPayments;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SiscoservPaymentsTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    private function paid(string $booking, array $charge = [], array $shipment = []): void
    {
        $this->charge(['status' => 1, 'payment_date' => '2026-10-15', ...$charge], [
            'embarque_id' => crc32($booking) % 100000, 'booking' => $booking, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 7, ...$shipment,
        ]);
    }

    /** @return list<string> */
    private function bookings(array $filters): array
    {
        return app(SiscoservPaymentsReport::class)($filters)->pluck('reserva')->all();
    }

    public function test_only_financial_opens_the_page(): void
    {
        $this->actingAs($this->user('manager'))->get(SiscoservPayments::getUrl())->assertForbidden();
        $this->actingAs($this->user('financial'))->get(SiscoservPayments::getUrl())->assertOk();
    }

    public function test_lists_only_paid_charges_of_maritime_imports(): void
    {
        $this->paid('OK');
        $this->paid('OPEN', ['status' => 0]);
        $this->paid('EXPO', shipment: ['impor_expor' => 'e']);
        $this->paid('AIR', shipment: ['tipo_embarque' => 'a']);

        $this->assertSame(['OK'], $this->bookings(['data_ini' => '2026-10-01']));
    }
}
