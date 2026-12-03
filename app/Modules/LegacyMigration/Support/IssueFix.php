<?php

namespace App\Modules\LegacyMigration\Support;

/**
 * Where and how to fix one migration issue (2026-11-12, asked for by the
 * admin: "the point where the app says to fix should carry a tab to where it
 * should be fixed ... which database and which one").
 *
 * Worked out when issues are listed, so issues stored before this existed
 * get it too. `where` is one of:
 *  - old_database: correct the row in the old portal's database, then re-run
 *    the step (database, table, row id, column and whose record it is);
 *  - app: correct it in this app (a link to the page, opening the record
 *    when the page supports it);
 *  - settings: a server setting (GitHub secret) and a redeploy;
 *  - rerun: nothing to edit; fix what blocked it, then re-run a step;
 *  - none: information only.
 */
final class IssueFix
{
    /** Codes whose data has to be corrected in the old database => the column to change. */
    private const OLD_DATABASE = [
        'NO_REG_NUMBER' => ['reg_number', 'If this is a real student, add their reg number (from the school\'s admission list). If it is a test, staff or unused account, mark this issue resolved instead: nothing needs importing.'],
        'REG_NUMBER_TOO_LONG' => ['reg_number', 'Shorten the reg number to 30 characters or fewer.'],
        'DUPLICATE_REG_NUMBER' => ['reg_number', 'Decide which row is the real student; correct or clear the reg number on the others.'],
        'DUPLICATE_EMAIL' => ['email', 'Decide which row is the real person; change or clear the email on the others.'],
        'MISSING_EMAIL' => ['email', 'Add a real email address (optional: without it the account gets a placeholder email).'],
        'REG_NUMBER_EMAIL_MISMATCH' => ['reg_number', 'Make the reg number and email agree on both rows, or confirm they are the same person.'],
        'COURSE_CODE_MISSING' => ['course_code', 'Add the course code.'],
        'FACULTY_NOT_FOUND' => ['faculty_id', 'Point the department at a faculty that exists (or leave it: it is filed under the default ODL faculty).'],
        'UNKNOWN_SESSION' => [null, 'Change the value to a session like 2025/2026.'],
        'UNKNOWN_LEVEL' => [null, 'Change the value to a level like 100.'],
        'UNKNOWN_PAYMENT_TYPE' => [null, 'Map this payment type in config/legacy_migration.php (payment_types), or correct the value in the old database.'],
    ];

    /** Codes fixed on a page of this app => [path, button label, what to do]. */
    private const APP = [
        'CURRENT_SESSION_NOT_ACTIVE' => ['/admin/academics/academic-year', 'Open Sessions', 'Set the session named in the message as the active session, with its current semester.'],
        'DEFAULT_GATEWAY_NOT_TRANSACTPAY' => ['/admin/configurations/payment-gateways', 'Open Payment Gateways', 'Older check (TransactPay only). Set any ready gateway as the institution default, then run the step again.'],
        'NO_DEFAULT_GATEWAY' => ['/admin/configurations/payment-gateways', 'Open Payment Gateways', 'Under Program routing, click Change on "Institution default" and pick the gateway to use (e.g. Credo). It must be enabled with its keys filled in.'],
        'DEFAULT_GATEWAY_FAILING' => ['/admin/configurations/payment-gateways', 'Open Payment Gateways', 'Edit the gateway, paste the right keys for its base URL, then click Test connection until it shows Healthy.'],
        'CREDO_GATEWAY_ENABLED' => ['/admin/configurations/payment-gateways', 'Open Payment Gateways', 'Older check: Credo may be used for new payments now. Mark this handled.'],
        'INSTANCE_RESET_UNLOCKED' => ['/admin/configurations/instance-reset', 'Open Instance Reset', 'Lock Instance Reset.'],
        'NO_FEE_TYPE' => ['/admin/finance/fees', 'Open Fees', 'Create the missing active fee type named in the message.'],
        'ROLE_MISSING' => ['/admin/configurations/roles', 'Open Roles', 'Create the missing role.'],
        'MAJOR_PROGRAM_MISSING' => ['/admin/academics/course-structure', 'Open Course Structure', 'Create the major program named in the message.'],
        'DEFAULT_DEPARTMENT' => ['/admin/academics/academic-structure', 'Open Academic Structure', 'Optional: move these people from "ODL General Studies" to their real department later.'],
        'COURSE_NOT_IN_CURRICULUM' => ['/admin/academics/courses-management', 'Open Courses', 'Set the course\'s level, semester, credit units and programme.'],
        'COURSE_PLACED_FROM_MOODLE' => ['/admin/academics/courses-management', 'Open Courses', 'Check the course\'s level, semester and credit units (credit units are 0 unless the old portal or Moodle had them).'],
        'COURSE_CODE_SHORTENED' => ['/admin/academics/courses-management', 'Open Courses', 'Check the shortened course code.'],
        'PAID_TWICE' => ['/admin/configurations/payment-checks?filter=all', 'Open Payment checks', 'Bursary: confirm both payments (search the person on Payment checks and click Check with Credo), refund one in the Credo dashboard, then mark this handled.'],
        'STUDENTS_NOT_IN_MOODLE' => ['/admin/lms-sync/users', 'Open LMS users', 'Push these students to the LMS once auto-sync is back on.'],
    ];

    /** Codes that need a server setting => [setting, what to do]. */
    private const SETTINGS = [
        'MOODLE_AUTO_SYNC_OFF' => ['MOODLE_AUTO_SYNC_ENABLED', 'After the Link LMS accounts step has run for real and LMS Sync > Users looks right, set MOODLE_AUTO_SYNC_ENABLED=true in the APP_ENV_FILE GitHub secret and redeploy. Until then nothing is sent to Moodle automatically, which is what you want during the migration.'],
        'MOODLE_AUTO_SYNC_ON' => ['MOODLE_AUTO_SYNC_ENABLED', 'Set MOODLE_AUTO_SYNC_ENABLED=false in the APP_ENV_FILE GitHub secret and redeploy, until the Moodle links step has run.'],
        'CURRENT_SESSION_SETTING_INVALID' => ['LEGACY_CURRENT_SESSION', 'Set the LEGACY_CURRENT_SESSION GitHub secret to a session like 2026/2027 (or delete it to use the old portal\'s active session) and redeploy.'],
        'CURRENT_SESSION_UNKNOWN' => ['LEGACY_CURRENT_SESSION', 'Set the LEGACY_CURRENT_SESSION GitHub secret to a session like 2026/2027 and redeploy.'],
        'MOODLE_DB_UNAVAILABLE' => ['MOODLE_DB_*', 'Check the MOODLE_DB_* GitHub secrets (host, database, user, password, prefix) and redeploy.'],
        'LEGACY_TABLE_MISSING' => ['LEGACY_DB_*', 'Check that LEGACY_DB_DATABASE points at the full copy of the old portal database.'],
    ];

    /** Information only. */
    private const NONE = ['EMAIL_IS_STAFF_ACCOUNT', 'STATUS_UPDATED', 'STUDENT_ROLE_WITHOUT_ADMISSION', 'MERGED_DUPLICATE', 'STALE_ID_MAP', 'LINKED_SAME_EMAIL', 'PLACEHOLDER_EMAIL', 'SEMESTER_DEFAULTED', 'NO_MOODLE_COURSE', 'PAID_AMOUNT_UNKNOWN', 'PASSWORD_FROM_OTHER_ROW', 'DUPLICATE_RECEIPT', 'UNPAID_INVOICE_REPLACED', 'FEE_TYPE_PLACEHOLDER', 'PASSWORD_NOT_BCRYPT', 'EMAIL_FROM_OTHER_ROW', 'MAJOR_PROGRAM_CODE_CHANGED', 'DUPLICATE_RESULT', 'INVOICE_EXISTS', 'BALANCE_AT_CURRENT_PRICE'];

    /**
     * @param array<string, mixed> $context the issue's stored context
     * @param array{database: ?string, record: ?string, studentMatric: ?string} $lookups resolved by the caller
     * @return array{where: string, title: string, steps: string, link: ?string, linkLabel: ?string, database: ?string, table: ?string, recordId: ?string, column: ?string, record: ?string, setting: ?string}
     */
    public static function for(string $code, string $step, ?string $table, ?string $legacyId, array $context, array $lookups): array
    {
        $base = ['link' => null, 'linkLabel' => null, 'database' => null, 'table' => null, 'recordId' => null, 'column' => null, 'record' => null, 'setting' => null];

        if ($code === 'LEVEL_DEFAULTED') {
            $matric = $lookups['studentMatric'];

            return [
                'where' => 'app',
                'title' => 'Fix in this app: Students',
                'steps' => 'Open the student and set Current Level to the right level, then save.'
                    . ' (The old record had no level: ' . ($table ?? 'record') . ' #' . $legacyId . ' in the old database.'
                    . ' Fixing it there does not update a student who was already imported.)',
                'link' => '/admin/users/students' . ($matric !== null ? '?matric=' . rawurlencode($matric) . '&edit=1' : ''),
                'linkLabel' => $matric !== null ? "Edit student $matric" : 'Open Students',
                'record' => $lookups['record'],
            ] + $base;
        }

        if (isset(self::OLD_DATABASE[$code])) {
            [$column, $what] = self::OLD_DATABASE[$code];
            $column ??= isset($context['column']) ? (string) $context['column'] : null;

            return [
                'where' => 'old_database',
                'title' => 'Fix in the old portal database' . ($lookups['database'] ? ' (' . $lookups['database'] . ')' : ''),
                'steps' => $what . ' Then run the ' . $step . ' step again.',
                'database' => $lookups['database'],
                'table' => $table,
                'recordId' => $legacyId,
                'column' => $column,
                'record' => $lookups['record'],
            ] + $base;
        }

        if (isset(self::APP[$code])) {
            [$link, $label, $what] = self::APP[$code];

            return ['where' => 'app', 'title' => 'Fix in this app: ' . preg_replace('/^Open /', '', $label), 'steps' => $what, 'link' => $link, 'linkLabel' => $label, 'record' => $lookups['record']] + $base;
        }

        if (isset(self::SETTINGS[$code])) {
            [$setting, $what] = self::SETTINGS[$code];

            return ['where' => 'settings', 'title' => 'Fix in the server settings (GitHub secrets)', 'steps' => $what, 'setting' => $setting] + $base;
        }

        // Check results codes with their own wording (2026-11-17). The
        // buttons under the box (AccountActions) do the fix itself.
        $verify = [
            'NOT_MIGRATED' => ['Import this person, or leave them out',
                'The message gives the reason an earlier step recorded. Fix that if needed, then use "Import this person now" (runs the people and payments steps for just this email). If it is a test or unwanted account, use "Leave out" and it is never imported or reported again.'],
            'PASSWORD_DIFFERS' => ['Give back the old password, or keep the new one',
                'Usually the person (or an admin) changed the password in the new app, or the email already had an account here. If they should sign in with their old portal password, use "Restore old password". If the new password is the one they use, mark this handled.'],
            'PAID_FEE_NOT_CREDITED' => ['Credit the fee as paid',
                'The old portal says it was paid but there was no Credo receipt and no price set here, so nothing was recorded. Use "Credit as paid" to re-run the payments step for this person: the fee is recorded as a PAID invoice (amount unknown) so they are not charged again.'],
        ];
        if (isset($verify[$code])) {
            [$title, $what] = $verify[$code];

            return ['where' => 'app', 'title' => $title, 'steps' => $what, 'table' => $table, 'recordId' => $legacyId, 'record' => $lookups['record']] + $base;
        }
        if (($code === 'OPEN_ERRORS' || $code === 'STEP_NOT_RUN') && $legacyId !== null) {
            return [
                'where' => 'rerun',
                'title' => $code === 'OPEN_ERRORS' ? 'Handle that step\'s errors' : 'Run that step for real',
                'steps' => $code === 'OPEN_ERRORS'
                    ? 'Open that step\'s issues, fix or mark each error handled, then run Check results again.'
                    : 'Run that step for real, then run Check results again.',
                'link' => $code === 'OPEN_ERRORS'
                    ? '/admin/configurations/legacy-migration/issues?step=' . rawurlencode($legacyId) . '&resolved=0&severity=error'
                    : '/admin/configurations/legacy-migration',
                'linkLabel' => $code === 'OPEN_ERRORS' ? "Open the $legacyId errors" : 'Open Legacy Migration',
            ] + $base;
        }

        if ($code === 'MATRIC_TAKEN' || $code === 'USERNAME_TAKEN' || $code === 'EMAIL_TAKEN') {
            return [
                'where' => 'app',
                'title' => 'Fix in this app: Users',
                'steps' => 'An account that the import did not create already uses this ' . ($code === 'EMAIL_TAKEN' ? 'email' : 'reg number')
                    . '. If it is the same person, delete or change that account; otherwise correct the old record. Then run the ' . $step . ' step again.',
                'link' => '/admin/users/summary',
                'linkLabel' => 'Open Users',
                'table' => $table,
                'recordId' => $legacyId,
                'record' => $lookups['record'],
            ] + $base;
        }

        if (in_array($code, self::NONE, true)) {
            return ['where' => 'none', 'title' => 'Nothing to fix', 'steps' => 'For your information only.'] + $base;
        }

        // RECORD_FAILED, *_NOT_MIGRATED, STEP_NOT_RUN, OPEN_ERRORS and the rest.
        return [
            'where' => 'rerun',
            'title' => 'Fix the cause, then re-run the step',
            'steps' => 'Read the message: it names what is missing (usually an earlier step that has not run live). Fix that, then run the ' . $step . ' step again.',
            'link' => '/admin/configurations/legacy-migration',
            'linkLabel' => 'Open Legacy Migration',
            'table' => $table,
            'recordId' => $legacyId,
            'record' => $lookups['record'],
        ] + $base;
    }

    /**
     * A short "whose record is this" line from an old-database row.
     *
     * @param array<string, mixed> $row
     */
    public static function describeRow(array $row): ?string
    {
        $name = trim(implode(' ', array_filter([
            $row['first_name'] ?? $row['firstname'] ?? null,
            $row['middle_name'] ?? $row['other_names'] ?? $row['othernames'] ?? null,
            $row['last_name'] ?? $row['surname'] ?? $row['lastname'] ?? null,
        ], fn ($v) => is_string($v) && trim($v) !== '')));
        $name = $name !== '' ? $name : (is_string($row['name'] ?? null) ? trim($row['name']) : '');
        $parts = array_filter([
            $name !== '' ? $name : null,
            ! empty($row['email']) ? 'email ' . $row['email'] : null,
            ! empty($row['reg_number']) ? 'reg number ' . $row['reg_number'] : null,
            ! empty($row['course_code']) ? 'course ' . $row['course_code'] : null,
            ! empty($row['course_title']) ? $row['course_title'] : null,
            ! empty($row['department_name']) ? $row['department_name'] : null,
            ! empty($row['reference']) ? 'reference ' . $row['reference'] : null,
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
