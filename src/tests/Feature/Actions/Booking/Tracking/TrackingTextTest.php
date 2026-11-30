<?php

namespace Tests\Feature\Actions\Booking\Tracking;

use App\Actions\Booking\Tracking\TrackingText;
use Tests\TestCase;

class TrackingTextTest extends TestCase
{
    public function test_keeps_the_formatting_of_html_messages_and_removes_what_is_dangerous(): void
    {
        $html = TrackingText::html('<p>Olá <strong>mundo</strong></p><script>alert(1)</script><img src=x onerror="alert(1)">');

        $this->assertStringContainsString('<p>Olá <strong>mundo</strong></p>', $html);
        $this->assertStringNotContainsString('alert', $html);
    }

    public function test_escapes_typed_text_and_turns_html_into_plain_text(): void
    {
        $this->assertSame("2 &lt; 3 e &lt;ana@dmf.test&gt;<br />\nfim", TrackingText::html("2 < 3 e <ana@dmf.test>\nfim"));
        $this->assertSame("BOOKING MADE:\nVessel: X & Y", TrackingText::plain('BOOKING MADE:<br>Vessel: X &amp; Y'));
    }
}
