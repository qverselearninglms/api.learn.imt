<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\Fee\Services\GatewayAssignmentService;
use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 11 - read-only. Re-checks the result against the old database, per
 * person, so go-live is decided on evidence:
 *   - every old student / applicant / tutor has an account
 *   - every carried-over password hash is byte-identical
 *   - every fee the old portal marks paid has a PAID / PARTIALLY_PAID invoice
 *   - paid Credo money in == Credo money imported (+ adjustments)
 *   - students are linked to Moodle; go-live settings are right
 */
class VerifyStep extends Step
{
    public function key(): string
    {
        return 'verify';
    }

    public function title(): string
    {
        return 'Check the result';
    }

    public function description(): string
    {
        return 'Compares the new app with the old database person by person: accounts, passwords, paid fees, Credo totals and Moodle links, plus go-live settings. Changes nothing. Go live only when this has no errors.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function legacyTables(): array
    {
        return ['application_payments', 'users'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $this->archive($ctx);
        $this->people($ctx, $lookups);
        $this->money($ctx);
        $this->moodle($ctx);
        $this->settings($ctx);
        $this->openErrors($ctx);
    }

    /** Every old row is in legacy_archive_rows, and none changed since it was copied. */
    private function archive(RunContext $ctx): void
    {
        $step = new ArchiveStep();
        $missing = 0;
        foreach ($step->tables($ctx->legacy) as $table) {
            $old = $ctx->legacy->table($table)->count();
            $kept = DB::table('legacy_archive_rows')->where('legacy_table', $table)->count();
            $ctx->line(sprintf('  archive %-28s old %8d  kept %8d', $table, $old, $kept));
            if ($kept < $old) {
                $missing += $old - $kept;
                $ctx->error('ARCHIVE_INCOMPLETE', 'archive_row', $table, null, ($old - $kept) . " row(s) of `$table` are not in the archive. Run the archive step again (it only adds what is missing or changed).", ['old' => $old, 'kept' => $kept]);
            }
        }
        if ($missing === 0) {
            $ctx->line('Archive: every old row is kept.');
        }
    }

    private function people(RunContext $ctx, Lookups $lookups): void
    {
        $paidFlags = ['application_payment_status' => 'APPLICATION', 'acceptance_fee_payment_status' => 'ACCEPTANCE', 'tuition_payment_status' => 'TUITION'];

        foreach (['application_payments', 'users'] as $table) {
            $this->eachLegacy($ctx, $table, function ($row) use ($ctx, $table, $paidFlags) {
                $isStaff = $table === 'users' && in_array($row->role, ['TEACHER', 'ADMIN', 'MANAGER'], true);
                $userId = $ctx->mapGet($table, $row->id, 'user');
                $email = LegacyValues::email($row->email ?? null);
                if ($userId === null) {
                    // Left out on purpose: not a problem (2026-11-17).
                    if ($email !== null && DB::table('legacy_migration_exclusions')->where('email', $email)->exists()) {
                        $ctx->skip('people', 'Left out on purpose (deleted or excluded by an admin).');

                        return;
                    }
                    if ($email !== null && ($staffId = self::staffAccount($email)) !== null) {
                        $ctx->skip('people', "Same person as staff account #$staffId; the old record is not imported.");

                        return;
                    }
                    $why = self::whyNotMigrated($table, (string) $row->id);
                    $ctx->error('NOT_MIGRATED', $isStaff ? 'staff_user' : 'user', $table, $row->id,
                        'This person has no account in the new app.' . ($why !== null ? " Reason: $why" : ' No earlier step recorded why (the step may not have reached them yet).'),
                        ['email' => $email, 'regNumber' => $row->reg_number, 'staff' => $isStaff]);
                    $ctx->count('people', 'failed');

                    return;
                }
                $user = DB::table('users')->where('id', $userId)->first(['password_hash', 'deleted_at']);
                if ($user === null || $user->deleted_at !== null) {
                    $ctx->skip('people', 'The account was deleted on purpose in the new app.');

                    return;
                }
                if (LegacyValues::isBcrypt($row->password) && $user?->password_hash !== $row->password) {
                    // Linked duplicates keep the first row's password; only flag a real loss.
                    $same = DB::table('legacy_id_map')->where('entity', 'user')->where('new_id', $userId)->count() > 1;
                    // Information only when two old rows became one person: a
                    // separate code so it is not shown the "restore" fix.
                    $ctx->issue($same ? 'info' : 'error', $same ? 'PASSWORD_FROM_OTHER_ROW' : 'PASSWORD_DIFFERS', 'user', $table, $row->id, $same
                        ? 'Linked to an account that keeps the password of the other old row for this person.'
                        : 'The new account\'s password is not the old one; this person cannot sign in with their current password.', ['newUserId' => (int) $userId, 'email' => $email]);
                }
                $ctx->count('people', 'created');

                if ($isStaff) {
                    return;
                }
                foreach ($paidFlags as $column => $category) {
                    if (! in_array(Str::upper((string) ($row->{$column} ?? '')), ['FULLY_PAID', 'PART_PAID'], true)) {
                        continue;
                    }
                    $credited = DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
                        ->where('invoices.user_id', $userId)->where('fee_types.category', $category)
                        ->whereIn('invoices.status', ['PAID', 'PARTIALLY_PAID'])->exists();
                    if (! $credited) {
                        $ctx->error('PAID_FEE_NOT_CREDITED', 'invoice', $table, $row->id, "The old portal marks $category as " . Str::upper((string) $row->{$column}) . ', but there is no paid invoice for it. This person would be asked to pay again.', ['category' => $category, 'email' => $email, 'newUserId' => (int) $userId]);
                    }
                }
            }, fn ($q) => $q->whereNull('deleted_at'), "Check people ($table)");
        }
    }

    private function money(RunContext $ctx): void
    {
        $types = array_keys(config('legacy_migration.payment_types'));
        $paid = config('legacy_migration.paid_statuses');
        $legacyPaid = (float) $ctx->legacy->table('payment_logs')
            ->whereIn(DB::raw('LOWER(TRIM(payment_type))'), $types)
            ->whereIn(DB::raw('LOWER(TRIM(status))'), $paid)->sum('amount');
        $archived = DB::table('legacy_credo_payments')->count();
        $legacyRows = $ctx->legacy->table('payment_logs')->count();
        if ($this->legacyHas($ctx, 'enrollments')) {
            $legacyRows += $ctx->legacy->table('enrollments')->count();
            // Same rule as the payments step (payment_status is a number column on some copies).
            $ctx->legacy->table('enrollments')->orderBy('id')->select(['id', 'paying_for', 'payment_status', 'amount'])
                ->each(function ($e) use (&$legacyPaid, $types) {
                    if (in_array(Str::lower(trim((string) $e->paying_for)), $types, true) && PaymentsStep::enrolmentPaid($e)) {
                        $legacyPaid += (float) $e->amount;
                    }
                });
        }
        $imported = (float) DB::table('payments')->where('verified_via', 'LEGACY_IMPORT')->where('gateway', 'credo')->sum('amount');
        $adjusted = (float) DB::table('payments')->where('verified_via', 'LEGACY_IMPORT')->where('gateway', 'LEGACY')->sum('amount');
        $notImported = (float) DB::table('legacy_credo_payments')->whereIn('import_status', ['NO_PERSON', 'NO_FEE_TYPE'])->sum('amount');
        $duplicates = (float) DB::table('legacy_credo_payments')->where('import_status', 'DUPLICATE')->sum('amount');

        $ctx->line(sprintf('Credo archive: %d of %d payment_logs + enrollments rows.', $archived, $legacyRows));
        $ctx->line(sprintf('Paid Credo money: old ₦%s | imported ₦%s | not imported ₦%s | duplicate receipts ₦%s | adjustments (no receipt) ₦%s',
            number_format($legacyPaid, 2), number_format($imported, 2), number_format($notImported, 2), number_format($duplicates, 2), number_format($adjusted, 2)));

        if ($archived < $legacyRows) {
            $ctx->error('CREDO_ARCHIVE_INCOMPLETE', 'payment', 'payment_logs', null, ($legacyRows - $archived) . ' Credo payment(s) (payment_logs + enrollments) are not in the archive yet. Run the payments step again.');
        }
        if (abs($legacyPaid - ($imported + $notImported + $duplicates)) > 1) {
            $ctx->error('CREDO_TOTAL_MISMATCH', 'payment', 'payment_logs', null, 'Paid Credo money in the old portal does not add up to imported + not imported + duplicates.', [
                'legacy' => $legacyPaid, 'imported' => $imported, 'notImported' => $notImported, 'duplicates' => $duplicates,
            ]);
        }
    }

    private function moodle(RunContext $ctx): void
    {
        $students = DB::table('legacy_id_map')->where('entity', 'student')->distinct()->pluck('new_id');
        $studentUsers = DB::table('students')->whereIn('id', $students)->pluck('user_id');
        $unlinked = DB::table('users')->whereIn('id', $studentUsers)->whereNull('deleted_at')->whereNotIn('id', DB::table('moodle_sync_users')->select('user_id'))->count();
        $ctx->line("Students without a Moodle link: $unlinked of {$studentUsers->count()}.");
        if ($unlinked > 0) {
            $ctx->warning('STUDENTS_NOT_IN_MOODLE', 'moodle_user', null, null, "$unlinked migrated student(s) have no Moodle link. When auto-sync is back on, the app will create Moodle accounts for them (they get a Moodle welcome email).", ['students' => $unlinked]);
        }
    }

    private function settings(RunContext $ctx): void
    {
        // Any ready default gateway (Credo or TransactPay), 2026-11-18.
        $gateway = app(GatewayAssignmentService::class)->effectiveGateway(null);
        if ($gateway === null) {
            $ctx->error('NO_DEFAULT_GATEWAY', 'gateway', null, null, 'No ready default payment gateway, so nobody can pay (payment start answers 502). Set the institution default gateway in Payment Gateways > Program routing.');
        } elseif ($gateway->health_status === 'FAILED') {
            $ctx->error('DEFAULT_GATEWAY_FAILING', 'gateway', null, null, "The default gateway {$gateway->display_name} fails its connection test" . ($gateway->health_message ? ": {$gateway->health_message}" : '.') . ' Fix its keys, then Test connection again.');
        } else {
            $ctx->line("Default gateway: {$gateway->display_name} ({$gateway->provider}), ready.");
        }
        $current = $ctx->currentSession();
        if ($current === null) {
            $ctx->error('CURRENT_SESSION_UNKNOWN', 'academic_session', null, null, 'Could not tell which session the old portal is running. Set LEGACY_CURRENT_SESSION, for example 2026/2027.');
        } elseif (! DB::table('academic_sessions')->where('name', $current)->where('is_active', true)->exists()) {
            $ctx->error('CURRENT_SESSION_NOT_ACTIVE', 'academic_session', null, $current, "$current is not the active session. Set it active (and its current semester) in Academic Calendar.");
        }
        if (DB::table('instance_reset_state')->where('id', 1)->value('locked') === 0) {
            $ctx->warning('INSTANCE_RESET_UNLOCKED', 'system', null, null, 'Instance reset is still unlocked. Lock it (System > Instance reset) right after go-live so no one can wipe the migrated data.');
        }
        if ((bool) config('moodle.auto_sync_enabled')) {
            $ctx->info('MOODLE_AUTO_SYNC_ON', 'moodle', null, null, 'Moodle auto-sync is on.');
        } else {
            $ctx->info('MOODLE_AUTO_SYNC_OFF', 'moodle', null, null, 'Moodle auto-sync is off. Turn it back on (MOODLE_AUTO_SYNC_ENABLED=true) once moodle_links has run.');
        }
    }

    private function openErrors(RunContext $ctx): void
    {
        foreach (StepCatalogue::keys() as $step) {
            if ($step === 'verify') {
                continue;
            }
            $runId = DB::table('legacy_migration_runs')->where('step', $step)->where('status', 'succeeded')->where('dry_run', false)->max('id')
                ?? DB::table('legacy_migration_runs')->where('step', $step)->where('status', 'succeeded')->max('id');
            if ($runId === null) {
                if (! StepCatalogue::get($step)->readOnly()) {
                    $ctx->error('STEP_NOT_RUN', 'step', null, $step, "Step \"$step\" has never run successfully for real.");
                }
                continue;
            }
            $n = DB::table('legacy_migration_issues')->where('run_id', $runId)->where('severity', 'error')->whereNull('resolved_at')->count();
            if ($n > 0) {
                $ctx->error('OPEN_ERRORS', 'step', null, $step, "Step \"$step\" still has $n unhandled error(s).", ['runId' => $runId, 'errors' => $n]);
            }
        }
    }

    /** A portal account with this email that the migration did not make and that is staff (not student/applicant). */
    private static function staffAccount(string $email): ?int
    {
        $id = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->whereNull('deleted_at')->value('id');
        if ($id === null || DB::table('legacy_id_map')->where('entity', 'user')->where('new_id', $id)->exists()) {
            return null;
        }
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $id)
            ->pluck('roles.name')->map(fn ($r) => Str::lower((string) $r))->all();

        return $roles !== [] && array_intersect($roles, ['student', 'applicant']) === [] ? (int) $id : null;
    }

    /** The latest open problem another step recorded for this old record, in words. */
    private static function whyNotMigrated(string $table, string $id): ?string
    {
        $i = DB::table('legacy_migration_issues')->where('legacy_table', $table)->where('legacy_id', $id)
            ->where('step', '!=', 'verify')->whereIn('severity', ['error', 'warning'])->whereNull('resolved_at')
            ->orderByDesc('id')->first(['step', 'code', 'message']);

        return $i === null ? null : "{$i->code} in the {$i->step} step: {$i->message}";
    }
}
