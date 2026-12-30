<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\UpdateEtd;
use App\Models\Embarque;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class UpdateEtdTest extends TestCase
{
    use LegacySchema;

    public function test_first_etd_is_set_without_history(): void
    {
        $booking = $this->booking();

        app(UpdateEtd::class)($booking, Carbon::parse('2026-11-10'), 7);

        $this->assertSame('2026-11-10', substr($booking->fresh()->saida_prevista, 0, 10));
        $this->assertSame(0, DB::table('rastreamento')->count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['booking' => 'BKG1']));
    }
}
