<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class OnlineDraftTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.draft_token.receive_token' => 'tok']);
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'impor_expor' => 'e']);
    }

    private function send(array $data, string $token = 'tok')
    {
        return $this->withToken($token)->postJson('/api/drafts/create', $data);
    }

    public function test_refuses_without_a_configured_or_valid_token(): void
    {
        $this->send(['booking_id' => 10, 'draft_id' => 1], 'bad')->assertUnauthorized();

        config(['services.draft_token.receive_token' => null]);
        $this->send(['booking_id' => 10, 'draft_id' => 1])->assertStatus(503);
        $this->assertSame(0, DB::table('bl_online')->count());
    }

    public function test_saves_the_draft_with_its_equipments_and_skips_the_ones_without_id(): void
    {
        $response = $this->send([
            'booking_id' => 10, 'draft_id' => 77, 'parent_draft_id' => 70, 'amend_number' => 2, 'shipper' => 'ACME', 'vessel_voyage' => 'MSC 1',
            'final_destination' => 'Santos', 'wood_packing_type' => 1,
            'equipments' => [
                ['equipment_id' => 3, 'container_number' => 'AAAA1', 'quantity' => 2, 'gross_weight' => 10.5, 'cubic_meters' => 3],
                ['container_number' => 'NO-ID'],
            ],
        ])->assertOk()->assertJsonPath('status', 'success');

        $draft = DB::table('bl_online')->first();
        $this->assertSame($draft->bl_online_id, $response->json('bl_id'));
        $this->assertSame([10, 77, 70, 2, 'ACME', 'MSC 1', 'Santos', 1, ''], [$draft->embarque_id, $draft->draft_id, $draft->parent_draft_id, $draft->version_number, $draft->shipper, $draft->vessel, $draft->place_delivery, $draft->tipo_madeira, $draft->consignee_tax_id]);
        $this->assertSame(['AAAA1'], DB::table('bl_online_equipments')->where('bl_id', $draft->bl_online_id)->pluck('container_number')->all());
    }

    public function test_a_failing_equipment_leaves_nothing_saved(): void
    {
        $this->send(['booking_id' => 10, 'draft_id' => 5, 'equipments' => [['equipment_id' => 3, 'container_number' => 'X']]])->assertStatus(500);

        $this->assertSame([0, 0], [DB::table('bl_online')->count(), DB::table('bl_online_equipments')->count()]);
    }

    public function test_validates_the_payload(): void
    {
        $this->send(['draft_id' => 1])->assertStatus(400);
        $this->send(['booking_id' => 10])->assertStatus(400);
        $this->send(['booking_id' => 99, 'draft_id' => 1])->assertNotFound();
        $this->withToken('tok')->postJson('/api/drafts/create', [])->assertStatus(400);
    }
}
