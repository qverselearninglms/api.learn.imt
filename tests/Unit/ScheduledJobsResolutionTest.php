<?php

namespace Tests\Unit;

use App\Console\Kernel as ConsoleKernel;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Guards the container-boot-order trick SystemLogController::scheduledJobs()
 * relies on: Illuminate\Console\Scheduling\Schedule is only ever populated as
 * a side effect of App\Console\Kernel's own constructor running (it
 * registers an Application::booted() callback that calls
 * defineConsoleSchedule(), which invokes Kernel::schedule($schedule)) — that
 * constructor never runs during a normal production HTTP request on its
 * own, only for `artisan` invocations (this test's own `artisan test`
 * process is itself a console invocation, so Schedule::class may already be
 * bound here regardless — not asserted either way, since it isn't the
 * behavior this controller actually depends on). What matters, and what
 * this asserts, is the one invariant SystemLogController::scheduledJobs()
 * needs to hold in a real request: resolving ConsoleKernel::class makes
 * every job defined in Kernel.php::schedule() show up on Schedule::class,
 * instead of silently returning zero events.
 */
class ScheduledJobsResolutionTest extends TestCase
{
    public function test_resolving_the_console_kernel_populates_the_schedule_with_every_defined_job(): void
    {
        $this->app->make(ConsoleKernel::class);

        $events = $this->app->make(Schedule::class)->events();
        $this->assertNotEmpty($events);

        $commands = collect($events)->map(fn($e) => $e->command)->filter()->values();
        $this->assertTrue($commands->contains(fn($c) => str_contains($c, 'moodle:sync-courses')));
        $this->assertTrue($commands->contains(fn($c) => str_contains($c, 'assessments:sync-all')));
        $this->assertTrue($commands->contains(fn($c) => str_contains($c, 'payments:reconcile-pending')));
        $this->assertTrue($commands->contains(fn($c) => str_contains($c, 'moodle:scan-enrollment-drift')));
    }
}
