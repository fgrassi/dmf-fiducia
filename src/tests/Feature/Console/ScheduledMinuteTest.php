<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ScheduledMinuteTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.cobranca.automatic_notices' => true, 'services.capas.automatic_routines' => true]);
    }

    #[TestWith(['financeiro:aviso-limite-cambio', '2026-11-16 08:00'])]
    #[TestWith(['financeiro:provisionamento-semanal', '2026-11-16 08:00'])]
    #[TestWith(['capas:resumo-gerar', '2026-11-16 02:00'])]
    public function test_routine_waiting_behind_others_still_runs_for_the_minute_the_scheduler_started(string $command, string $startedAt): void
    {
        $this->startScheduler("{$startedAt}:05");

        $this->travel(7)->minutes();

        $this->assertTrue($this->scheduled($command)->filtersPass($this->app));
    }

    public function test_routine_of_another_minute_does_not_run(): void
    {
        $this->startScheduler('2026-11-16 08:01:00');

        $this->assertFalse($this->scheduled('financeiro:aviso-limite-cambio')->filtersPass($this->app));
    }

    private function startScheduler(string $at): void
    {
        $this->travelTo($at);

        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
    }

    private function scheduled(string $command): Event
    {
        return collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains($event->command, $command));
    }
}
