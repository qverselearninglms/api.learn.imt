<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Services\FeeGeneratorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Backend brief item 8 (2026-09-28): missing invoices used to depend
 * entirely on the student opening their fees page (POST /fees/invoices/
 * resolve). Acceptance already raises its own acceptance-fee invoice
 * directly (AdmissionOfferService::accept()), and course registration now
 * resolves on its own too (EnrollmentService::enroll()); this nightly sweep
 * is the safety net for everyone else — e.g. a student who registered
 * before a new mandatory fee type was added, or was never billed for
 * another reason. resolveForUser() is idempotent (creates only what's
 * missing), so re-running this every night is safe.
 */
class ResolveMissingInvoices extends Command
{
    protected $signature = 'fees:resolve-missing';

    protected $description = 'Create any missing mandatory invoices for every active user with a student record';

    public function handle(FeeGeneratorService $generator): int
    {
        $userIds = Student::query()->where('status', 'ACTIVE')->pluck('user_id');
        $this->info("Resolving invoices for {$userIds->count()} active student(s)...");

        $created = 0;
        foreach ($userIds->chunk(200) as $chunk) {
            foreach (User::query()->whereIn('id', $chunk)->get() as $user) {
                try {
                    $result = $generator->resolveForUser($user);
                    $created += $result['created'];
                } catch (Throwable $e) {
                    Log::warning('fees:resolve-missing failed for one user', ['userId' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->info("Created {$created} invoice(s).");

        return self::SUCCESS;
    }
}
