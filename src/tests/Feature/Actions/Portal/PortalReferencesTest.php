<?php

namespace Tests\Feature\Actions\Portal;

use App\Actions\Portal\PortalReferences;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPortalBookings;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PortalReferencesTest extends TestCase
{
    use BuildsPortalBookings, LegacySchema;

    public function test_a_booking_is_enabled_only_with_a_carrier_that_has_portal_scac_and_the_mapped_fields(): void
    {
        $references = app(PortalReferences::class);

        $this->assertTrue($references->enabled($this->portalBooking()));
        $this->assertSame(['Armador não habilitado para integração com o portal.'], $references->validate($this->portalBooking(['integracao_portal' => 0])));
        $this->assertSame(['SCAC do armador não informado.'], $references->validate($this->portalBooking(['scac' => ''])));
        $this->assertSame(['Campo obrigatório ausente na reserva: reserva.booking.'], $references->validate($this->portalBooking(booking: ['booking' => ''])));
        $this->assertFalse($references->enabled($this->portalBooking(booking: ['booking' => ''])));
    }

    public function test_the_map_follows_the_operation_of_the_booking(): void
    {
        $carrier = ['integracao_portal_refs_impo' => json_encode(['carrierBookingReference' => 'bl.mbl']), 'integracao_portal_refs_expo' => json_encode(['transportDocumentReference' => 'bl.hbl'])];

        $this->assertSame([['carrierBookingReference' => 'MBL1']], app(PortalReferences::class)->queries($this->portalBooking($carrier)));
        $this->assertSame([['transportDocumentReference' => 'HBL1']], app(PortalReferences::class)->queries($this->portalBooking($carrier, ['impor_expor' => 'e'])));
    }

    public function test_the_bl_fills_in_when_the_booking_has_no_master_or_house_number(): void
    {
        $booking = $this->portalBooking(['integracao_portal_refs_impo' => json_encode(['carrierBookingReference' => 'bl.mbl'])], ['master_bl' => '']);
        DB::table('bl')->insert(['embarque_id' => $booking->getKey(), 'mbl_number' => ' MBL-BL ']);

        $this->assertSame([['carrierBookingReference' => 'MBL-BL']], app(PortalReferences::class)->queries($booking));
    }

    public function test_hmm_needs_booking_and_container_mapped_and_queries_each_container_with_the_booking(): void
    {
        $references = app(PortalReferences::class);

        $this->assertSame(['Armador HMM exige mapear Booking armador e Container no cadastro do armador.'], $references->validate($this->portalBooking(['scac' => 'HDMU'])));

        $booking = $this->portalBooking(['scac' => 'HDMU', 'integracao_portal_refs_impo' => json_encode(['carrierBookingReference' => 'reserva.booking', 'equipmentReference' => 'bl.equipamento.nr_container'])], ['booking' => 'HMM1']);
        $this->containers($booking, 'abcd1234567', 'ABCD1234567', 'EFGH7654321');

        $this->assertSame(
            [['carrierBookingReference' => 'HMM1', 'equipmentReference' => 'ABCD1234567'], ['carrierBookingReference' => 'HMM1', 'equipmentReference' => 'EFGH7654321']],
            $references->queries($booking),
        );
    }

    public function test_other_carriers_accept_only_one_parameter_per_query(): void
    {
        $carrier = ['integracao_portal_refs_impo' => json_encode(['carrierBookingReference' => 'reserva.booking', 'transportDocumentReference' => 'bl.mbl'])];

        $this->assertSame(['Este armador aceita apenas um parâmetro por consulta (exceto HMM: booking + container).'], app(PortalReferences::class)->validate($this->portalBooking($carrier)));
    }

    public function test_a_container_map_without_containers_is_not_consultable(): void
    {
        $booking = $this->portalBooking(['integracao_portal_refs_impo' => json_encode(['equipmentReference' => 'bl.equipamento.nr_container'])]);

        $this->assertSame(['Campo obrigatório ausente na reserva: bl.equipamento.nr_container.'], app(PortalReferences::class)->validate($booking));
    }
}
