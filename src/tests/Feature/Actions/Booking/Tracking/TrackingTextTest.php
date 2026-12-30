<?php

namespace Tests\Feature\Actions\Booking\Tracking;

use App\Actions\Booking\Tracking\TrackingText;
use Tests\TestCase;

class TrackingTextTest extends TestCase
{
    public function test_escapes_typed_text_and_turns_html_into_plain_text(): void
    {
        $this->assertSame("2 &lt; 3 e &lt;ana@dmf.test&gt;<br />\nfim", TrackingText::html("2 < 3 e <ana@dmf.test>\nfim"));
        $this->assertSame("BOOKING MADE:\nVessel: X & Y", TrackingText::plain('BOOKING MADE:<br>Vessel: X &amp; Y'));
    }
}
