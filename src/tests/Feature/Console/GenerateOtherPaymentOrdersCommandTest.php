<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class GenerateOtherPaymentOrdersCommandTest extends TestCase
{
    use LegacySchema;

    public function test_is_scheduled_only_when_the_automatic_generation_is_on(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'ordens-pagamento-outros:gerar'));

        config(['services.ordem_pagamento_outros.automatic_generation' => false]);
        $this->assertFalse($event->filtersPass($this->app));

        config(['services.ordem_pagamento_outros.automatic_generation' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
