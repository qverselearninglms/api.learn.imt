<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\Fee\Services\GatewayAssignmentService;
use App\Modules\LegacyMigration\Support\LegacyCurrentSession;
use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use App\Modules\LegacyMigration\Support\StepBlockedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 1 - read-only. Proves the legacy DB is reachable, counts it, and
 * turns every data problem that would break a later step into an issue
 * BEFORE anything is written. Live runs of later steps stay blocked while
 * the latest preflight has open `error` issues.
 */
class PreflightStep extends Step
{
    public const REQUIRED_TABLES = [
        'application_payments', 'application_forms', 'users', 'payment_logs', 'faculties', 'departments',
        'courses', 'course_categories', 'course_assignments', 'student_course_enrolments', 'student_results',
        'tutor_course_assignment', 'academic_sessions',
    ];

    public function key(): string
    {
        return 'preflight';
    }

    public function title(): string
    {
        return 'Check both systems';
    }

    public function description(): string
    {
        return 'Connects to the old database, counts every table and lists every problem that would break the migration (duplicate emails or reg numbers, unknown sessions or payment types). Also checks this app is ready: roles exist, a ready default payment gateway is set and Moodle auto-sync is off. Changes nothing.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function legacyTables(): array
    {
        return self::REQUIRED_TABLES;
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $this->assertLegacyConnection($ctx);

        [$current, $source] = $ctx->currentSessionInfo();
        $setting = config('legacy_migration.current_session');
        if (LegacyCurrentSession::invalidOverride($setting)) {
            $ctx->error('CURRENT_SESSION_SETTING_INVALID', 'academic_session', null, null, "LEGACY_CURRENT_SESSION is set to \"$setting\", which is not a session. Use the form 2026/2027. Until then the import uses $current ($source).");
        }
        if ($current === null) {
            $ctx->error('CURRENT_SESSION_UNKNOWN', 'academic_session', 'academic_sessions', null, "Could not tell which session the old portal is running ($source). Set LEGACY_CURRENT_SESSION, for example 2026/2027.");
        }

        $ctx->setTotal(9, 'checks');
        $this->checkTables($ctx);
        $ctx->tick();
        $this->checkPeople($ctx);
        $ctx->tick();
        $this->checkRegNumbers($ctx);
        $ctx->tick();
        $this->checkSessionsAndLevels($ctx);
        $ctx->tick();
        $this->checkPayments($ctx);
        $ctx->tick();
        $this->checkTargetRoles($ctx, $lookups);
        $ctx->tick();
        $this->checkGateway($ctx);
        $ctx->tick();
        $this->checkMoodle($ctx);
        $ctx->tick();
        $this->checkCollisions($ctx);
        $ctx->tick();
    }

    private function checkTables(RunContext $ctx): void
    {
        foreach (self::REQUIRED_TABLES as $table) {
            if (! $this->legacyHas($ctx, $table)) {
                $ctx->error('LEGACY_TABLE_MISSING', 'table', $table, null, "The old database has no `$table` table.");
                continue;
            }
            $ctx->line(sprintf('  %-28s %8d rows', $table, $ctx->legacy->table($table)->count()));
        }
        // Every column of every old table must have a known destination
        // (config/legacy_schema_map.php); the archive step keeps full rows.
        $compare = app(\App\Modules\LegacyMigration\Services\SchemaCompare::class)->compare($ctx->legacy);
        foreach ($compare['problems'] as $p) {
            $ctx->issue($p['severity'], $p['code'], 'schema', $p['table'], $p['column'], $p['message'], $p['context'] ?? []);
        }
        $ctx->line(sprintf('Schema map: %d old tables, %d columns, %d unmapped, %d with a missing target.',
            $compare['summary']['tables'], $compare['summary']['columns'], $compare['summary']['unmapped'], $compare['summary']['missingTargets']));
    }

    private function checkPeople(RunContext $ctx): void
    {
        $missingEmail = 0;
        $badPassword = 0;
        foreach (['application_payments', 'users'] as $table) {
            if (! $this->legacyHas($ctx, $table)) {
                continue;
            }
            $ctx->legacy->table($table)->whereNull('deleted_at')->orderBy('id')
                ->select(['id', 'email', 'password', 'reg_number'])
                ->chunkById(1000, function ($rows) use ($ctx, $table, &$missingEmail, &$badPassword) {
                    foreach ($rows as $r) {
                        if (LegacyValues::email($r->email) === null) {
                            // Same reg number on an application_payments row with
                            // a good email: they merge and that email is used.
                            if ($table === 'users' && trim((string) $r->reg_number) !== ''
                                && ($good = $ctx->legacy->table('application_payments')->whereNull('deleted_at')->where('reg_number', trim((string) $r->reg_number))->value('email')) !== null
                                && LegacyValues::email($good) !== null) {
                                $ctx->info('EMAIL_FROM_OTHER_ROW', 'user', $table, $r->id, "No valid email here (\"{$r->email}\"), but the same reg number's application record has " . LegacyValues::email($good) . '; that email is used.');
                                continue;
                            }
                            $missingEmail++;
                            $ctx->warning('MISSING_EMAIL', 'user', $table, $r->id, 'No valid email. The account will get a placeholder email and must sign in with the reg number.', ['email' => $r->email, 'regNumber' => $r->reg_number]);
                        }
                        if (! LegacyValues::isBcrypt($r->password)) {
                            $badPassword++;
                            $ctx->info('PASSWORD_NOT_BCRYPT', 'user', $table, $r->id, 'The old password is not stored in a form that can be carried over. This person signs in with "Forgot password" the first time. Nothing to fix.');
                        }
                    }
                });

            // Two different, live rows sharing one email in the same table.
            $dupes = $ctx->legacy->table($table)->whereNull('deleted_at')->whereNotNull('email')->where('email', '<>', '')
                ->select(DB::raw('LOWER(TRIM(email)) as e'), DB::raw('COUNT(*) as n'), DB::raw('GROUP_CONCAT(id) as ids'))
                ->groupBy('e')->having('n', '>', 1)->get();
            foreach ($dupes as $d) {
                $ctx->error('DUPLICATE_EMAIL', 'user', $table, explode(',', (string) $d->ids)[0], "Email {$d->e} is used by {$d->n} rows in `$table` (ids {$d->ids}). Decide which is real, and change or delete the others in the old database.", ['email' => $d->e, 'ids' => $d->ids]);
            }
        }
        $ctx->line("  people without a valid email: $missingEmail; passwords that cannot be carried over: $badPassword");
    }

    private function checkRegNumbers(RunContext $ctx): void
    {
        foreach (['application_payments', 'users'] as $table) {
            if (! $this->legacyHas($ctx, $table)) {
                continue;
            }
            $dupes = $ctx->legacy->table($table)->whereNull('deleted_at')->whereNotNull('reg_number')->where('reg_number', '<>', '')
                ->select(DB::raw('UPPER(TRIM(reg_number)) as r'), DB::raw('COUNT(*) as n'), DB::raw('GROUP_CONCAT(id) as ids'))
                ->groupBy('r')->having('n', '>', 1)->get();
            foreach ($dupes as $d) {
                $ctx->error('DUPLICATE_REG_NUMBER', 'student', $table, explode(',', (string) $d->ids)[0], "Reg number {$d->r} is used by {$d->n} rows in `$table` (ids {$d->ids}).", ['regNumber' => $d->r, 'ids' => $d->ids]);
            }
            $long = $ctx->legacy->table($table)->whereNull('deleted_at')->whereRaw('CHAR_LENGTH(TRIM(reg_number)) > 30')->get(['id', 'reg_number']);
            foreach ($long as $r) {
                $ctx->error('REG_NUMBER_TOO_LONG', 'student', $table, $r->id, "Reg number \"{$r->reg_number}\" is longer than 30 characters, the limit for matric numbers.");
            }
        }

        // Same reg number on both sides but different emails = two people or a typo.
        if ($this->legacyHas($ctx, 'application_payments') && $this->legacyHas($ctx, 'users')) {
            $clash = $ctx->legacy->table('application_payments as a')
                ->join('users as u', DB::raw('UPPER(TRIM(u.reg_number))'), '=', DB::raw('UPPER(TRIM(a.reg_number))'))
                ->whereNull('a.deleted_at')->whereNull('u.deleted_at')->where('a.reg_number', '<>', '')
                ->whereRaw('LOWER(TRIM(COALESCE(a.email, ""))) <> LOWER(TRIM(COALESCE(u.email, "")))')
                ->get(['a.id as aid', 'u.id as uid', 'a.reg_number', 'a.email as ae', 'u.email as ue']);
            foreach ($clash as $c) {
                $ctx->warning('REG_NUMBER_EMAIL_MISMATCH', 'student', 'application_payments', $c->aid, "Reg number {$c->reg_number} is on application_payments #{$c->aid} ({$c->ae}) and users #{$c->uid} ({$c->ue}). They will be treated as ONE student; the application_payments email wins.", ['usersId' => $c->uid]);
            }
        }
    }

    private function checkSessionsAndLevels(RunContext $ctx): void
    {
        $sources = [
            ['application_payments', 'academic_session'], ['application_payments', 'current_academic_session'],
            ['users', 'academic_session'], ['payment_logs', 'academic_session'], ['student_results', 'session'],
            ['tutor_course_assignment', 'academic_session'], ['academic_sessions', 'name'],
        ];
        foreach ($sources as [$table, $column]) {
            if (! $this->legacyHas($ctx, $table, $column)) {
                continue;
            }
            $values = $ctx->legacy->table($table)->whereNotNull($column)->where($column, '<>', '')
                ->select($column . ' as v', DB::raw('COUNT(*) as n'))->groupBy('v')->get();
            foreach ($values as $row) {
                if (LegacyValues::session($row->v) === null) {
                    $ctx->error('UNKNOWN_SESSION', 'session', $table, null, "`$table.$column` has \"{$row->v}\" ({$row->n} rows), which is not a session like 2025/2026.", ['value' => $row->v, 'rows' => $row->n, 'column' => $column]);
                }
            }
        }

        foreach ([['application_payments', 'level'], ['users', 'level'], ['course_categories', 'level'], ['student_results', 'level']] as [$table, $column]) {
            if (! $this->legacyHas($ctx, $table, $column)) {
                continue;
            }
            $values = $ctx->legacy->table($table)->whereNotNull($column)->where($column, '<>', '')
                ->select($column . ' as v', DB::raw('COUNT(*) as n'))->groupBy('v')->get();
            foreach ($values as $row) {
                if (LegacyValues::level($row->v) === null) {
                    $ctx->warning('UNKNOWN_LEVEL', 'level', $table, null, "`$table.$column` has \"{$row->v}\" ({$row->n} rows), which is not a level like 100. Those students start at 100 level.", ['value' => $row->v, 'rows' => $row->n]);
                }
            }
        }
    }

    private function checkPayments(RunContext $ctx): void
    {
        if (! $this->legacyHas($ctx, 'payment_logs')) {
            return;
        }
        $map = config('legacy_migration.payment_types');
        $paid = config('legacy_migration.paid_statuses');

        $types = $ctx->legacy->table('payment_logs')->select('payment_type as v', DB::raw('COUNT(*) as n'), DB::raw('SUM(amount) as total'))->groupBy('v')->get();
        foreach ($types as $t) {
            $key = Str::lower(trim((string) $t->v));
            if (! isset($map[$key])) {
                $ctx->error('UNKNOWN_PAYMENT_TYPE', 'payment', 'payment_logs', null, "Payment type \"{$t->v}\" ({$t->n} payments, ₦" . number_format((float) $t->total) . ") is not mapped to Application, Acceptance or Tuition. Add it to config/legacy_migration.php `payment_types`.", ['value' => $t->v, 'rows' => $t->n, 'amount' => (float) $t->total]);
            } else {
                $ctx->line(sprintf('  payment type %-32s -> %-11s %6d rows  ₦%s', '"' . $t->v . '"', $map[$key], $t->n, number_format((float) $t->total)));
            }
        }

        $statuses = $ctx->legacy->table('payment_logs')->select('status as v', DB::raw('COUNT(*) as n'))->groupBy('v')->get();
        foreach ($statuses as $s) {
            $counted = in_array(Str::lower(trim((string) $s->v)), $paid, true);
            $ctx->line(sprintf('  payment status %-12s %6d rows -> %s', '"' . $s->v . '"', $s->n, $counted ? 'counted as paid' : 'NOT counted as paid (kept in the Credo archive only)'));
        }

        // Second Credo flow: enrollments.paying_for (verified when payment_status = 1).
        if ($this->legacyHas($ctx, 'enrollments')) {
            $rows = $ctx->legacy->table('enrollments')->select('paying_for as v', 'payment_status as s', DB::raw('COUNT(*) as n'), DB::raw('SUM(amount) as total'))->groupBy('v', 's')->get();
            foreach ($rows as $t) {
                $isPaid = PaymentsStep::enrolmentPaid((object) ['payment_status' => $t->s]);
                $key = Str::lower(trim((string) $t->v));
                if ($isPaid && ! isset($map[$key])) {
                    $ctx->error('UNKNOWN_PAYMENT_TYPE', 'payment', 'enrollments', null, "enrollments.paying_for \"{$t->v}\" ({$t->n} paid payments, ₦" . number_format((float) $t->total) . ") is not mapped to Application, Acceptance or Tuition. Add it to config/legacy_migration.php `payment_types`, or these people may be charged again.", ['value' => $t->v, 'rows' => $t->n, 'amount' => (float) $t->total]);
                } else {
                    $ctx->line(sprintf('  enrollments %-32s %-8s -> %-11s %6d rows  ₦%s', '"' . $t->v . '"', $isPaid ? 'paid' : 'unpaid', $map[$key] ?? '-', $t->n, number_format((float) $t->total)));
                }
            }
        }

        if ($this->legacyHas($ctx, 'application_payments')) {
            $orphans = $ctx->legacy->table('payment_logs as p')
                ->leftJoin('application_payments as a', 'a.id', '=', 'p.user_id')
                ->whereNull('a.id')->count();
            if ($orphans > 0) {
                $ctx->warning('PAYMENT_PERSON_NOT_FOUND', 'payment', 'payment_logs', null, "$orphans payment(s) point at no application_payments row. The payments step will try the users table, then archive the rest unmatched.", ['rows' => $orphans]);
            }
        }
    }

    private function checkTargetRoles(RunContext $ctx, Lookups $lookups): void
    {
        foreach (['super_admin', 'admin', 'student', 'tutor', 'applicant'] as $role) {
            if ($lookups->roleId($role) === null) {
                $ctx->error('ROLE_MISSING', 'role', null, null, "Role `$role` does not exist in the new app. Run the role seeder.");
            }
        }
        $code = config('legacy_migration.major_program_code');
        $majorId = $lookups->majorProgramId();
        if ($majorId === null) {
            $ctx->error('MAJOR_PROGRAM_MISSING', 'major_program', null, null, "Major program `$code` (LEGACY_MAJOR_PROGRAM_CODE) does not exist in the new app, and no migrated programme points at another one. Create it in Course Structure with code $code.");
        } elseif (! DB::table('major_programs')->where('code', $code)->exists()) {
            $m = DB::table('major_programs')->where('id', $majorId)->first(['name', 'code']);
            $ctx->info('MAJOR_PROGRAM_CODE_CHANGED', 'major_program', null, null, "No major program has code `$code` any more; using \"{$m?->name}\" ({$m?->code}), where the migrated programmes already are. Set LEGACY_MAJOR_PROGRAM_CODE={$m?->code} to make this explicit.");
        }
    }

    /**
     * Any ready default gateway will do (2026-11-18): the go-live gateway is
     * the admin's choice (Credo or TransactPay), no longer TransactPay only.
     */
    private function checkGateway(RunContext $ctx): void
    {
        $gateway = app(GatewayAssignmentService::class)->effectiveGateway(null);
        if ($gateway === null) {
            $ctx->error('NO_DEFAULT_GATEWAY', 'gateway', null, null, 'No ready default payment gateway, so nobody can pay. In Payment Gateways, set the institution default gateway (Program routing) to a gateway whose keys are filled in.');

            return;
        }
        $ctx->line("  default gateway: {$gateway->display_name} ({$gateway->provider}), ready");
        if ($gateway->health_status === 'FAILED') {
            $ctx->warning('DEFAULT_GATEWAY_FAILING', 'gateway', null, null, "The default gateway {$gateway->display_name} fails its connection test" . ($gateway->health_message ? ": {$gateway->health_message}" : '.') . ' Payments will fail until it passes.');
        }
    }

    private function checkMoodle(RunContext $ctx): void
    {
        if ((bool) config('moodle.auto_sync_enabled')) {
            $ctx->error('MOODLE_AUTO_SYNC_ON', 'moodle', null, null, 'MOODLE_AUTO_SYNC_ENABLED is on. Turn it off (set it to false in the APP_ENV_FILE secret and redeploy) until the moodle_links step has run, or imported students could get duplicate Moodle accounts and welcome emails.');
        }
    }

    /** Emails / reg numbers already used by accounts that were NOT created by this migration. */
    private function checkCollisions(RunContext $ctx): void
    {
        foreach (['application_payments', 'users'] as $table) {
            if (! $this->legacyHas($ctx, $table)) {
                continue;
            }
            $ctx->legacy->table($table)->whereNull('deleted_at')->orderBy('id')->select(['id', 'email', 'reg_number'])
                ->chunkById(1000, function ($rows) use ($ctx, $table) {
                    $emails = [];
                    $usernames = [];
                    foreach ($rows as $r) {
                        if (($e = LegacyValues::email($r->email)) !== null) {
                            $emails[$e] = $r->id;
                        }
                        if (trim((string) $r->reg_number) !== '') {
                            $usernames[Str::lower(trim($r->reg_number))] = $r->id;
                        }
                    }
                    $migrated = DB::table('legacy_id_map')->where('entity', 'user')->pluck('new_id')->all();

                    $taken = DB::table('users')->whereIn(DB::raw('LOWER(email)'), array_keys($emails))->whereNotIn('id', $migrated)->get(['id', 'email']);
                    foreach ($taken as $u) {
                        $legacyId = $emails[Str::lower($u->email)] ?? null;
                        // A staff/admin account with the same email: the same
                        // person, left out on import (People::leftOutAsStaff).
                        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $u->id)
                            ->pluck('roles.name')->map(fn ($r) => Str::lower((string) $r))->all();
                        if ($roles !== [] && array_intersect($roles, ['student', 'applicant']) === []) {
                            $ctx->info('EMAIL_IS_STAFF_ACCOUNT', 'user', $table, $legacyId, "{$u->email} is staff account #{$u->id} (" . implode(', ', $roles) . '). Same person: this old record is left out on import.', ['newUserId' => $u->id]);

                            continue;
                        }
                        $ctx->error('EMAIL_TAKEN', 'user', $table, $legacyId, "{$u->email} already belongs to account #{$u->id} in the new app, which this migration did not create. Delete that account (if it is a test) or change one of the emails.", ['newUserId' => $u->id]);
                    }
                    $taken = DB::table('users')->whereIn(DB::raw('LOWER(username)'), array_keys($usernames))->whereNotIn('id', $migrated)->get(['id', 'username']);
                    foreach ($taken as $u) {
                        $legacyId = $usernames[Str::lower($u->username)] ?? null;
                        $ctx->error('USERNAME_TAKEN', 'user', $table, $legacyId, "Username {$u->username} (a reg number) already belongs to account #{$u->id} in the new app.", ['newUserId' => $u->id]);
                    }
                });
        }
    }

    /**
     * Connects, and when that fails says exactly which settings the running
     * app used (never the password) and what usually fixes it - a bare
     * driver error such as "[1524] Plugin 'unix_socket' is not loaded" does
     * not tell anyone that LEGACY_DB_USERNAME was simply empty.
     */
    private function assertLegacyConnection(RunContext $ctx): void
    {
        $name = (string) config('legacy_migration.connection', 'legacy');
        $cfg = (array) config("database.connections.$name");
        $username = trim((string) ($cfg['username'] ?? ''));
        $database = trim((string) ($cfg['database'] ?? ''));
        $using = sprintf(
            'host=%s port=%s database=%s user=%s password=%s socket=%s',
            $cfg['host'] ?? '(empty)', $cfg['port'] ?? '(empty)', $database ?: '(empty)', $username ?: '(empty)',
            ($cfg['password'] ?? '') === '' ? '(empty)' : 'set', ($cfg['unix_socket'] ?? '') ?: '(none)'
        );
        $cached = app()->configurationIsCached()
            ? ' The config is cached: after editing .env on the server run `php artisan config:cache` (a deploy does this).'
            : '';

        $missing = array_keys(array_filter(['LEGACY_DB_DATABASE' => $database, 'LEGACY_DB_USERNAME' => $username], fn ($v) => $v === ''));
        if ($missing !== []) {
            throw new StepBlockedException(sprintf(
                'The legacy database is not configured: %s %s empty in the running app (%s). Set %s as GitHub secrets and redeploy - with sync_env on, a deploy replaces the server .env, so a hand edit there is lost.%s',
                implode(' and ', $missing), count($missing) > 1 ? 'are' : 'is', $using, count($missing) > 1 ? 'them' : 'it', $cached
            ));
        }

        try {
            $ctx->legacy->getPdo();
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $hint = match (true) {
                str_contains($msg, '[1524]'), str_contains($msg, '[1698]') => ' MySQL refused that user with socket-only login: the username is wrong or is a system account (root). Use the cPanel user, prefix included (e.g. qverselearning_legacy_reader).',
                str_contains($msg, '[1045]') => ' Wrong username or password. On cPanel both the user and database names carry the account prefix (qverselearning_...).',
                str_contains($msg, '[1044]'), str_contains($msg, '[1049]') => ' The user cannot see that database, or it does not exist. In cPanel > MySQL Databases, add the user to the database with SELECT.',
                str_contains($msg, '[2002]') => ' The database server was not reachable at that host/port. On the same server use 127.0.0.1 and 3306.',
                default => '',
            };
            throw new StepBlockedException("Cannot connect to the legacy database ($using): $msg.$hint$cached");
        }
    }
}
