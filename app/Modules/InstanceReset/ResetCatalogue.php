<?php

namespace App\Modules\InstanceReset;

/**
 * Instance reset (proposal, 2026-10-05) — the reset catalogue
 * (BACKEND_HANDOFF.md §2.1), built from this codebase's real, current
 * schema (every live migration as of 2026-10-05), not from the design
 * docs' own TABLE_AUDIT.md — that audit was written against an
 * introspection of a sibling deployment and predates several tables this
 * codebase already has live (the whole Progression and Payment Routing
 * modules). Every table below is confirmed to exist via this codebase's
 * own migrations; none of TABLE_AUDIT.md's "(proposed / may not exist
 * yet)" tables (siwes_*, graduation_*, evaluation_*, parent_*,
 * student_request_*, id_card_*, certificates, alumni,
 * document_verification*, consent_records, legal_notices, course_forms,
 * exam_dockets, senate_approvals, late_registrations,
 * registration_changes/extensions, course_advisers, public_invoices,
 * automation_runs, notification_reminders_sent, parent_access_log,
 * secret_reveal_attempts, two_factor_challenges, user_backup_codes,
 * user_two_factor, notification_preferences, moodle_category_health_issues,
 * consent_purposes, evaluation_questionnaires/questions,
 * id_card_serial_counters, student_request_types,
 * course_offering_major_programs) are included — they aren't in this
 * database, so a reset has nothing to clear in them. When one of these is
 * eventually built, it needs a row added to self::TABLES (and, if it's a
 * RESET_TABLES or RESET_PROTECTED_TABLES entry) in the same
 * change that creates it — the "every table is catalogued" test
 * (BACKEND_HANDOFF.md §9) is the guard against forgetting.
 */
final class ResetCatalogue
{
    public const CLASS_CLEAR = 'CLEAR';
    public const CLASS_CLEAR_PARTIAL = 'CLEAR_PARTIAL';
    public const CLASS_RESET = 'RESET';
    public const CLASS_PRESERVE = 'PRESERVE';
    public const CLASS_RUN_STATE = 'RUN_STATE';

    /** @return list<array{key: string, label: string, description: string, order: int}> */
    public static function groups(): array
    {
        return [
            ['key' => 'admissions', 'label' => 'Admissions & applicants', 'order' => 1, 'description' => 'Applicant forms, documents and academic records, admission offers and programme choices, applicant progress, old-portal import records, and applicant-only login accounts. The admission process and form (steps and questions), admission cycles and sequence rules are kept.'],
            ['key' => 'students', 'label' => 'Students & student records', 'order' => 2, 'description' => 'Student records and documents, clearances, session standings and promotion runs, and student-only login accounts.'],
            ['key' => 'teaching', 'label' => 'Teaching, registration & results', 'order' => 3, 'description' => 'Course offerings and lecturer assignments, timetables and exam schedules, attendance, course registration, grades, result sheets and adjustments, and CGPA history.'],
            ['key' => 'finance-transactions', 'label' => 'Finance transactions', 'order' => 4, 'description' => 'Invoices, payments, gateway transactions and webhook logs, and bulk fee generation jobs.'],
            ['key' => 'communications', 'label' => 'Communications & logs', 'order' => 5, 'description' => 'Announcements, notifications, the audit trail of the test period, the student problems log, and failed queue jobs.'],
            ['key' => 'lms', 'label' => 'LMS (Moodle) links & Moodle content', 'order' => 6, 'description' => 'Deletes, in Moodle, the categories, courses, users, cohorts, enrolments, calendar events and grade items the portal created, then clears the portal\'s own Moodle mapping tables, pulled grades, grade-item mappings and drift/reconcile records.'],
            ['key' => 'accounts', 'label' => 'Staff & user accounts', 'order' => 7, 'description' => 'Every login account except super_admin accounts, with their role grants, staff and lecturer profiles, tokens and password resets.'],
            ['key' => 'campus', 'label' => 'Hostel allocations', 'order' => 8, 'description' => 'Room allocations. Hostels, blocks, rooms and venues are kept.'],
        ];
    }

    /**
     * Every table a reset may empty completely (TRUNCATE where nothing
     * surviving points at it, row-by-row otherwise - InstanceResetJob).
     * Explicit on purpose (2026-11-19): a table is never emptied because it
     * was discovered in the schema, only because it is listed here, so a
     * new table is safe until someone decides to add it.
     */
    public const RESET_TABLES = [
        // admissions (applicant data; the admission configuration is protected)
        'admission_applications', 'application_academic_records', 'application_documents', 'admissions',
        'admission_program_choices', 'admission_stage_progress',
        'legacy_migration_runs', 'legacy_migration_issues', 'legacy_id_map', 'legacy_credo_payments',
        'legacy_archive_rows', 'legacy_run_records', 'legacy_migration_exclusions',
        // students
        'student_clearances', 'student_documents', 'student_session_standings', 'promotion_run_items', 'promotion_runs', 'students',
        // teaching
        'attendance', 'cgpa_history', 'class_schedules', 'course_lecturers', 'course_offering_lecturers', 'course_offerings', 'exam_schedules',
        'grade_adjustments', 'grade_adjustment_batches', 'grade_pull_jobs', 'grades', 'result_sheets', 'student_enrollments',
        'term_result_summaries',
        // finance transactions
        'fee_generation_jobs', 'payment_gateway_logs', 'payment_transactions', 'payments', 'idempotency_keys',
        'gateway_webhook_events', 'payment_reconcile_runs', 'invoices',
        // communications & logs
        'announcements', 'audit_logs', 'failed_jobs', 'notifications', 'user_problem_events',
        // lms
        'moodle_enrollment_drift', 'moodle_enrollment_drift_scans', 'moodle_grade_item_mappings', 'moodle_sync_assessments',
        'moodle_sync_calendar_events', 'moodle_sync_categories', 'moodle_sync_cohort_members', 'moodle_sync_cohorts',
        'moodle_sync_courses', 'moodle_sync_enrollments', 'moodle_sync_grades', 'moodle_sync_lecturer_assignments',
        'moodle_sync_reconcile_previews', 'moodle_sync_users',
        // accounts (profiles go with their login)
        'lecturers', 'staff', 'password_resets',
        // campus (allocations only)
        'hostel_allocations',
    ];

    /**
     * Tables a reset only partly clears, row by row and never truncated:
     * the super_admin accounts and their grants and tokens survive
     * (InstanceResetService::usersToDelete()).
     */
    public const RESET_PARTIAL_TABLES = ['users', 'user_roles', 'refresh_tokens', 'personal_access_tokens'];

    /**
     * Tables a reset must never touch, with why. Before 2026-11-19 the
     * admission configuration, academic structure, finance configuration,
     * campus setup and system defaults were cleared (and some re-seeded);
     * a reset wiped ESUT's application form questions. A run refuses to
     * start if any of these is also in RESET_TABLES or RESET_PARTIAL_TABLES
     * (assertConsistent()), and checks their row counts and MAX(id) are
     * unchanged when it finishes.
     */
    public const RESET_PROTECTED_TABLES = [
        // admission configuration
        'admission_step_definitions' => 'Admission process and form steps',
        'admission_form_fields' => 'Application form questions',
        'admission_sequence_rule_settings' => 'Admission sequence rules',
        'admission_cycles' => 'Admission cycles',
        'admission_cycle_requirements' => 'Admission cycle requirements',
        // academic structure (admission steps point at programs and major programs)
        'major_programs' => 'Academic structure', 'faculties' => 'Academic structure', 'departments' => 'Academic structure',
        'programs' => 'Academic structure', 'academic_units' => 'Academic structure', 'courses' => 'Academic structure',
        'program_courses' => 'Academic structure', 'course_prerequisites' => 'Academic structure',
        'academic_sessions' => 'Academic structure', 'semesters' => 'Academic structure', 'cohorts' => 'Academic structure',
        'result_policies' => 'Academic structure', 'promotion_policies' => 'Academic structure',
        // system defaults
        'academic_unit_types' => 'System defaults', 'levels' => 'System defaults', 'grading_schemes' => 'System defaults',
        'grade_scales' => 'System defaults', 'settings' => 'Institution settings', 'feature_flags' => 'Feature switches',
        'notification_templates' => 'Notification templates', 'clearance_types' => 'Clearance types',
        // finance configuration
        'fee_types' => 'Finance configuration', 'payment_gateways' => 'Finance configuration',
        'gateway_credentials' => 'Finance configuration', 'settlement_accounts' => 'Finance configuration',
        'settlement_account_gateway_links' => 'Finance configuration', 'split_rules' => 'Finance configuration',
        'split_rule_entries' => 'Finance configuration', 'major_program_gateway_assignments' => 'Finance configuration',
        'gateway_assignment_history' => 'Finance configuration',
        // campus setup
        'hostels' => 'Campus setup', 'hostel_blocks' => 'Campus setup', 'hostel_rooms' => 'Campus setup', 'venues' => 'Campus setup',
        // reference data and the framework
        'roles' => 'System role catalogue',
        'permissions' => 'Permission catalogue',
        'role_permissions' => 'Role to permission matrix',
        'countries' => 'Nigeria location reference data',
        'states' => 'Nigeria location reference data',
        'local_governments' => 'Nigeria location reference data',
        'feature_registry' => 'Feature catalogue',
        'revoked_access_tokens' => 'JWT deny-list — clearing it would re-validate revoked tokens until they expire',
        'migrations' => 'Framework table',
        'instance_reset_state' => 'This feature\'s own run-state',
        'instance_reset_runs' => 'This feature\'s own run-state',
        'instance_reset_run_steps' => 'This feature\'s own run-state',
        'instance_reset_previews' => 'This feature\'s own run-state',
    ];

    /**
     * table => group key, for every RESET_TABLES and RESET_PARTIAL_TABLES
     * entry (assertConsistent() checks it covers exactly those). `users`
     * is split by role at delete time; it is listed under `accounts`, its
     * broadest owner.
     */
    public const TABLE_GROUP = [
        // admissions
        'admission_applications' => 'admissions',
        'application_academic_records' => 'admissions',
        'application_documents' => 'admissions',
        'admissions' => 'admissions',
        'admission_program_choices' => 'admissions',
        'admission_stage_progress' => 'admissions',
        'legacy_migration_runs' => 'admissions',
        'legacy_migration_issues' => 'admissions',
        'legacy_id_map' => 'admissions',
        'legacy_credo_payments' => 'admissions',
        'legacy_archive_rows' => 'admissions',
        'legacy_run_records' => 'admissions',
        'legacy_migration_exclusions' => 'admissions',

        // students
        'student_clearances' => 'students',
        'student_documents' => 'students',
        'student_session_standings' => 'students',
        'promotion_run_items' => 'students',
        'promotion_runs' => 'students',
        'students' => 'students',

        // teaching
        'attendance' => 'teaching',
        'cgpa_history' => 'teaching',
        'class_schedules' => 'teaching',
        'course_lecturers' => 'teaching',
        'course_offering_lecturers' => 'teaching',
        'course_offerings' => 'teaching',
        'exam_schedules' => 'teaching',
        'grade_adjustments' => 'teaching',
        'grade_adjustment_batches' => 'teaching',
        'grade_pull_jobs' => 'teaching',
        'grades' => 'teaching',
        'result_sheets' => 'teaching',
        'student_enrollments' => 'teaching',
        'term_result_summaries' => 'teaching',

        // finance-transactions
        'fee_generation_jobs' => 'finance-transactions',
        'payment_gateway_logs' => 'finance-transactions',
        'payment_transactions' => 'finance-transactions',
        'payments' => 'finance-transactions',
        'idempotency_keys' => 'finance-transactions',
        'gateway_webhook_events' => 'finance-transactions',
        'payment_reconcile_runs' => 'finance-transactions',
        'invoices' => 'finance-transactions',

        // communications
        'announcements' => 'communications',
        'audit_logs' => 'communications',
        'failed_jobs' => 'communications',
        'notifications' => 'communications',
        'user_problem_events' => 'communications',

        // lms
        'moodle_enrollment_drift' => 'lms',
        'moodle_enrollment_drift_scans' => 'lms',
        'moodle_grade_item_mappings' => 'lms',
        'moodle_sync_assessments' => 'lms',
        'moodle_sync_calendar_events' => 'lms',
        'moodle_sync_categories' => 'lms',
        'moodle_sync_cohort_members' => 'lms',
        'moodle_sync_cohorts' => 'lms',
        'moodle_sync_courses' => 'lms',
        'moodle_sync_enrollments' => 'lms',
        'moodle_sync_grades' => 'lms',
        'moodle_sync_lecturer_assignments' => 'lms',
        'moodle_sync_reconcile_previews' => 'lms',
        'moodle_sync_users' => 'lms',

        // accounts
        'lecturers' => 'accounts',
        'password_resets' => 'accounts',
        'personal_access_tokens' => 'accounts',
        'staff' => 'accounts',
        'refresh_tokens' => 'accounts',
        'user_roles' => 'accounts',
        'users' => 'accounts',

        // campus
        'hostel_allocations' => 'campus',
    ];

    /** table => class. Anything in TABLE_GROUP not listed here defaults to CLASS_CLEAR. */
    public const TABLE_CLASS = [
        'users' => self::CLASS_CLEAR_PARTIAL,
        'user_roles' => self::CLASS_CLEAR_PARTIAL,
        'refresh_tokens' => self::CLASS_CLEAR_PARTIAL,
        'personal_access_tokens' => self::CLASS_CLEAR_PARTIAL,
    ];

    /**
     * Group-level cascade closure (README.md §4) — clearing a group also
     * clears every row elsewhere that references a row of that group
     * through an ownership relationship. Transitive; ClosureResolver
     * computes the full closure from this. Since 2026-11-19 the academic
     * structure, finance configuration, campus setup and institution
     * configuration groups are gone (protected), so nothing cascades from
     * them; campus is room allocations only, which nothing depends on.
     */
    public const GROUP_CASCADES_TO = [
        // Not `accounts` (2026-11-19): applicant-only logins go through the
        // role split (ClosureResolver adds the account tables); staff stay.
        'admissions' => ['finance-transactions', 'communications'],
        'students' => ['admissions', 'teaching', 'finance-transactions', 'communications', 'lms', 'accounts', 'campus'],
        'teaching' => ['lms'],
        'finance-transactions' => [],
        'communications' => [],
        'lms' => [],
        'accounts' => ['admissions', 'students', 'teaching', 'finance-transactions', 'communications', 'lms', 'campus'],
        'campus' => [],
    ];

    /**
     * Refuses to run with a catalogue that could clear a protected table.
     * Called when a run starts and when the groups are listed.
     */
    public static function assertConsistent(): void
    {
        $protected = array_keys(self::RESET_PROTECTED_TABLES);
        $clearable = array_merge(self::RESET_TABLES, self::RESET_PARTIAL_TABLES);

        $overlap = array_values(array_intersect($clearable, $protected));
        if ($overlap !== []) {
            throw new \LogicException('Instance reset catalogue error: protected tables are also listed to be cleared: ' . implode(', ', $overlap));
        }

        $grouped = array_keys(self::TABLE_GROUP);
        $missing = array_values(array_diff($clearable, $grouped));
        $extra = array_values(array_diff($grouped, $clearable));
        if ($missing !== [] || $extra !== []) {
            throw new \LogicException('Instance reset catalogue error: TABLE_GROUP must cover exactly RESET_TABLES and RESET_PARTIAL_TABLES. '
                . ($missing !== [] ? 'Not in a group: ' . implode(', ', $missing) . '. ' : '')
                . ($extra !== [] ? 'Grouped but not listed: ' . implode(', ', $extra) . '.' : ''));
        }
    }

    public static function isProtected(string $table): bool
    {
        return array_key_exists($table, self::RESET_PROTECTED_TABLES);
    }

    public static function groupOf(string $table): ?string
    {
        return self::TABLE_GROUP[$table] ?? null;
    }

    public static function classOf(string $table): string
    {
        return self::TABLE_CLASS[$table] ?? self::CLASS_CLEAR;
    }

    /** @return list<string> every table this catalogue knows, in no particular order */
    public static function allTables(): array
    {
        return array_keys(self::TABLE_GROUP);
    }

    public static function tablesInGroup(string $groupKey): array
    {
        return array_keys(array_filter(self::TABLE_GROUP, fn ($g) => $g === $groupKey));
    }
}
