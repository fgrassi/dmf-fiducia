<?php

namespace Tests\Feature\Actions\Notices;

use App\Actions\Notices\SendNoticeMail;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SendNoticeMailTest extends TestCase
{
    use LegacySchema;

    public function test_a_send_failure_returns_false_and_does_not_stop_the_next_send(): void
    {
        $realMailer = app('mail.manager');
        Mail::shouldReceive('html')->once()->andThrow(new RuntimeException('smtp fora do ar'));
        $first = app(SendNoticeMail::class)('Um', '<p>1</p>', ['x@cliente.com']);

        Mail::swap($realMailer);
        $second = app(SendNoticeMail::class)('Dois', '<p>2</p>', ['y@cliente.com']);

        $this->assertFalse($first);
        $this->assertTrue($second);
        $this->assertSame(['Dois'], $this->sentSubjects()->all());
    }
}
