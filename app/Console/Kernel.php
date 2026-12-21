<?php

namespace App\Console;

use App\Models\Payment\Invoice;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Insights (2026-12-14): profiles, predictions, outcome labels and retraining, nightly.
        $schedule->command('insights:run')->dailyAt('01:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));
        $schedule->command('ai:prune-conversations')->dailyAt('02:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));
        $schedule->command('ai:sync-materials')->dailyAt('03:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));
        $schedule->command('ai:check-alerts')->everyFiveMinutes()->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));
        // payment_workflow.md — invoices left PENDING past their due date are
        // marked OVERDUE once a day.
        $schedule->call(function (): void {
            Invoice::query()
                ->where('status', 'PENDING')
                ->where('due_date', '<', now())
                ->update(['status' => 'OVERDUE']);
        })->daily()->description('Mark PENDING invoices past due_date as OVERDUE (payment_workflow.md)');

        // fee_workflow.md §6 says the webhook is the source of truth, but a
        // payer who never completes the browser redirect back to us has
        // nothing else to trigger a recheck if the webhook is also down (as
        // it was in production on 2026-09-04 - see
        // ReconcilePendingGatewayPayments's own docblock). This is the
        // belt-and-suspenders third path: proactively re-verify against
        // Credo directly instead of waiting on either of the other two.
        // Every 5 minutes since 2026-10-10 (was 15): the sooner a dropped
        // webhook is caught, the sooner the payer sees the true status.
        $schedule->command('payments:reconcile-pending')->everyFiveMinutes()->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Payment routing (proposal, 2026-09-29) §4 (automation table) —
        // every enabled gateway's connectivity check + auto-failover.
        // Schema::hasTable() guarded the same way PaymentService::
        // initiatePayment() is, so this scheduled closure is a safe no-op
        // before `php artisan migrate` has actually created
        // payment_gateways (the scheduler itself can't be gated on a
        // migration having run).
        $schedule->call(function (): void {
            if (\Illuminate\Support\Facades\Schema::hasTable('payment_gateways')) {
                \App\Modules\Fee\Jobs\GatewayHealthCheckJob::dispatchSync();
            }
        })->name('payment-gateway-health-check')->everyFiveMinutes()->withoutOverlapping()
            ->description('Payment gateway health check + auto-failover');

        // AssessmentsService::listForStudent() only ever reads the local
        // moodle_sync_assessments table - nothing pulled it from Moodle
        // automatically before this, so real assignments/quizzes on
        // Moodle never reached the portal until an admin manually ran
        // POST /assessments/sync-all (which had never happened).
        $schedule->command('assessments:sync-all')->everyThirtyMinutes()->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Same shape of bug as assessments above, found live 2026-09-17: the
        // courses/course_offerings tables were completely empty in
        // production because CourseSyncController::pull() only ever ran
        // when an admin called it by hand, which had never happened - a
        // part-time student saw "0 open offerings to register" despite
        // real courses existing in Moodle. Runs the same pullCourses() an
        // admin would trigger via POST /moodle-sync/courses/pull, so a
        // course created in Moodle reaches the portal without anyone
        // needing to remember to sync it by hand.
        //
        // Was briefly everyMinute() (2026-09-17) to verify the just-added
        // crontab entry (scripts/deploy.sh) actually fires — confirmed live
        // via storage/logs/scheduler.log: first run created the 10
        // not-yet-synced courses and updated the 2 pulled manually earlier
        // that day, every run after that a clean steady-state (0 created,
        // 12 updated, no errors). Reverted to the intended cadence here.
        $schedule->command('moodle:sync-courses')->everyThirtyMinutes()->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Old reg numbers the old portal has issued since the migration (2026-11-26).
        $schedule->command('legacy:fill-old-reg-numbers')->dailyAt('01:15')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Results-from-Moodle: queue a grade pull for every major program
        // whose result_policies.auto_pull_enabled is on (active semesters).
        $schedule->command('results:pull-moodle')->dailyAt('03:00')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // ENROLLMENT_DRIFT.md §6 — "daily at 02:00, so the report is fresh
        // each morning without anyone pressing a button."
        $schedule->command('moodle:scan-enrollment-drift')->dailyAt('02:00')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Backend brief item 8 (2026-09-28) — invoice resolution's nightly
        // safety net; acceptance and enrollment already resolve on their
        // own event now (AdmissionOfferService::accept(),
        // EnrollmentService::enroll()), this catches everyone else.
        // Course groups (2026-11-28): General Studies... from Moodle, before the offerings run.
        $schedule->command('courses:sync-course-groups')->dailyAt('00:20')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Curriculum offerings (2026-11-25): every session's offerings from the curriculum.
        $schedule->command('courses:generate-offerings')->dailyAt('00:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // 2026-11-27: admins and super admins: Moodle roles, and Manager in every (new) course.
        $schedule->command('moodle:sync-admin-access')->dailyAt('01:15')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // 2026-11-25: payments written without a session (old-portal imports) get one.
        $schedule->command('payments:assign-sessions')->dailyAt('00:45')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        $schedule->command('fees:resolve-missing')->dailyAt('01:00')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));

        // Backend brief item 5 (2026-09-28) — GPA/CGPA recompute already
        // runs per-event on publish/amend (PublishService), this is the
        // nightly catch-up for anything that slipped through (e.g. a grade
        // published before this ran, or a failed queued job).
        $schedule->command('results:recompute-missing-cgpa')->dailyAt('04:00')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/scheduler.log'));
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
