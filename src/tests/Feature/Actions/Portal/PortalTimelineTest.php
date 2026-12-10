<?php

namespace Tests\Feature\Actions\Portal;

use App\Actions\Portal\PortalEvents;
use App\Actions\Portal\PortalTimeline;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPortalBookings;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PortalTimelineTest extends TestCase
{
    use BuildsPortalBookings, LegacySchema;

    public function test_documentation_events_do_not_enter_the_timeline_or_the_unread_count(): void
    {
        $booking = $this->portalBooking();
        $this->event($booking, ['eventID' => 'a', 'eventType' => 'SHIPMENT', 'eventCode' => 'ISSU']);
        $this->event($booking, ['eventID' => 'b', 'eventType' => 'TRANSPORT', 'eventCode' => 'ISSU']);
        $this->event($booking, ['eventID' => 'c', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'equipmentReference' => 'ABCD1234567', 'eventDateTime' => '2026-12-01T10:00:00Z']);

        $timeline = $this->timeline($booking);

        $this->assertCount(1, $timeline);
        $this->assertSame(['Gate in'], collect($timeline[0]['location_groups'])->flatMap(fn ($g) => collect($g['events'])->pluck('title'))->all());
        $this->assertSame([$booking->getKey() => 1], app(PortalEvents::class)->unreadCounts([$booking->getKey(), 0]));
    }

    public function test_the_vessel_events_go_into_every_container_and_the_summary_splits_actual_from_estimated(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $booking = $this->portalBooking();
        $port = ['eventLocation' => ['locationName' => 'Santos Terminal Embraport', 'UNLocationCode' => 'BRSSZ']];
        $this->event($booking, ['eventID' => 'v1', 'eventType' => 'TRANSPORT', 'eventCode' => 'DEPA', 'eventClassifierCode' => 'ACT', 'eventDateTime' => '2026-12-02T10:00:00Z', 'transportCall' => ['vessel' => ['vesselName' => 'MSC ANA']]] + $port);
        $this->event($booking, ['eventID' => 'v2', 'eventType' => 'TRANSPORT', 'eventCode' => 'ARRI', 'eventClassifierCode' => 'EST', 'eventDateTime' => '2026-12-20T10:00:00Z']);
        $this->event($booking, ['eventID' => 'c1', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'eventClassifierCode' => 'ACT', 'eventDateTime' => '2026-12-01T10:00:00Z', 'equipmentReference' => 'BBBB1234567', 'ISOEquipmentCode' => '45G1'] + $port);
        $this->event($booking, ['eventID' => 'c2', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'eventClassifierCode' => 'ACT', 'eventDateTime' => '2026-12-01T09:00:00Z', 'equipmentReference' => 'AAAA1234567']);

        $timeline = $this->timeline($booking);

        $this->assertSame(['AAAA1234567', 'BBBB1234567'], array_column($timeline, 'label'));
        $this->assertSame("40' Dry High", $timeline[1]['equipment_type']);
        $this->assertSame('Vessel departure', $timeline[1]['latest_actual_event']['title']);
        $this->assertSame('MSC ANA', $timeline[1]['latest_actual_event']['vessel']);
        $this->assertSame('Santos', $timeline[1]['latest_actual_event']['location']);
        $this->assertSame('Santos Terminal Embraport', $timeline[1]['latest_actual_event']['facility']);
        $this->assertSame('Vessel arrival', $timeline[1]['estimated_arrival_event']['title']);
        $this->assertCount(3, collect($timeline[0]['location_groups'])->flatMap(fn ($g) => $g['events']));
    }

    public function test_old_events_are_read_from_the_description_and_a_booking_with_only_vessel_events_has_one_transport_block(): void
    {
        $booking = $this->portalBooking();
        $this->event($booking, [], descricao: 'Gate in (Planejado) — container ABCD1234567 — em Santos.');
        $this->event($booking, ['eventID' => 'v', 'eventType' => 'TRANSPORT', 'eventCode' => 'DEPA', 'emptyIndicatorCode' => 'EMPTY']);

        $timeline = $this->timeline($booking);

        $this->assertSame(['ABCD1234567'], array_column($timeline, 'label'));
        $titles = collect($timeline[0]['location_groups'])->flatMap(fn ($g) => collect($g['events'])->pluck('title'))->sort()->values()->all();
        $this->assertSame(['Gate in', 'Vessel departure Empty'], $titles);
        $planned = collect($timeline[0]['location_groups'])->flatMap(fn ($g) => $g['events'])->firstWhere('event_code', 'GTIN');
        $this->assertSame(['PLN', true, 'Santos'], [$planned['classifier'], $planned['is_estimated'], $planned['location']]);

        $vesselOnly = $this->portalBooking();
        $this->event($vesselOnly, ['eventID' => 'w', 'eventType' => 'TRANSPORT', 'eventCode' => 'ARRI']);

        $this->assertSame(['Navio / transporte'], array_column($this->timeline($vesselOnly), 'label'));
    }

    public function test_the_equipment_type_falls_back_to_the_bl_and_then_to_the_only_type_of_the_booking(): void
    {
        $booking = $this->portalBooking();
        DB::table('tipo_container')->insert(['tipo_container_id' => 5, 'nome' => "40' HC"]);
        $this->containers($booking, 'AAAA1234567');
        DB::table('container')->update(['tipo_container_id' => 5]);
        DB::table('mercadoria')->insert(['embarque_id' => $booking->getKey(), 'tipo_container_id' => 5]);
        $this->event($booking, ['eventID' => 'a', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'equipmentReference' => 'AAAA1234567']);
        $this->event($booking, ['eventID' => 'b', 'eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN', 'equipmentReference' => 'ZZZZ1234567']);

        $this->assertSame(["40' Dry High", "40' Dry High"], array_column($this->timeline($booking), 'equipment_type'));
    }

    public function test_marking_read_changes_only_the_chosen_events_of_the_booking(): void
    {
        $booking = $this->portalBooking();
        $other = $this->portalBooking();
        [$one, $two] = [$this->event($booking, ['eventID' => 'a']), $this->event($booking, ['eventID' => 'b'])];
        $this->event($other, ['eventID' => 'c']);

        $this->assertSame(1, app(PortalEvents::class)->markRead($booking->getKey(), [$one]));
        $this->assertSame(1, app(PortalEvents::class)->markRead($booking->getKey()));
        $this->assertSame(0, DB::table('integracao_portal_evento')->where('embarque_id', $booking->getKey())->where('lido', 0)->count());
        $this->assertSame(1, DB::table('integracao_portal_evento')->where('embarque_id', $other->getKey())->where('lido', 0)->count());
    }

    /** @return list<array<string, mixed>> */
    private function timeline(Embarque $booking): array
    {
        return app(PortalTimeline::class)->build(app(PortalEvents::class)->forBooking($booking->getKey()), $booking);
    }

    private function event(Embarque $booking, array $payload, ?string $descricao = null): int
    {
        return DB::table('integracao_portal_evento')->insertGetId([
            'embarque_id' => $booking->getKey(), 'deduplication_key' => md5(json_encode($payload).random_int(1, 999999)), 'event_type' => $payload['eventType'] ?? null,
            'event_datetime' => null, 'descricao' => $descricao ?? PortalEvents::description($payload), 'payload' => json_encode($payload), 'lido' => 0, 'created_at' => '2026-12-01',
        ]);
    }
}
