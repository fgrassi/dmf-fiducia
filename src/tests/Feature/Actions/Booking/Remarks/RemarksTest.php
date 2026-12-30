<?php

namespace Tests\Feature\Actions\Booking\Remarks;

use App\Actions\Booking\Remarks\SaveBookingNotes;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class RemarksTest extends TestCase
{
    use LegacySchema;

    public function test_unchanged_notes_leave_no_history_and_blank_notes_become_null(): void
    {
        $booking = $this->booking(['embarque_obs' => 'igual']);

        app(SaveBookingNotes::class)($booking, 'igual', 7);
        $this->assertSame(0, DB::table('rastreabilidade_alteracao')->count());

        app(SaveBookingNotes::class)($booking, '', 7);
        $this->assertNull($booking->fresh()->embarque_obs);
        $this->assertSame(1, DB::table('rastreabilidade_alteracao')->count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['embarque_id' => 10, 'booking' => 'BKG1']));
    }
}
