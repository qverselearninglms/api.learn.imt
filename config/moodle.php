<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Moodle Connection
    |--------------------------------------------------------------------------
    | Matches moodle-sync-laravel.zip's config/moodle.php pattern — read from
    | .env, not the `settings` table (that was this codebase's original
    | approach, per moodle_sync_workflow.md §11-12; superseded 2026-08-21 to
    | standardize on this pattern instead).
    */
    'base_url' => rtrim(env('MOODLE_BASE_URL', ''), '/'),
    // LMS_API_TOKEN (its own GitHub secret) is the token to use; the older
    // LMS_API_TOKEN is only a fallback when it is not set.
    'api_token' => env('LMS_API_TOKEN') ?: env('LMS_API_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Multi-Structure Portal restructure, README.md §7
    |--------------------------------------------------------------------------
    | Shared secret for the auth_userkey (or equivalent) SSO plugin —
    | deliberately separate from api_token above: this mints one-time
    | student login keys, not webservice/rest/server.php calls, and using
    | the same token for both would let a leaked SSO secret also grant
    | full webservice access.
    */
    'userkey_secret' => env('MOODLE_USERKEY_SECRET', ''),

    'rest_format' => 'json',

    'default_category_id' => (int) env('MOODLE_DEFAULT_CATEGORY_ID', 1),

    'roles' => [
        'student' => (int) env('MOODLE_STUDENT_ROLE_ID', 5),
        'teacher' => (int) env('MOODLE_TEACHER_ROLE_ID', 3),
        'manager' => (int) env('MOODLE_MANAGER_ROLE_ID', 1),
    ],

    // Moodle role short names (2026-11-25): the ids are looked up in Moodle by
    // these (MoodleRoleResolver); the ids above are only the fallback when
    // Moodle's database can't be read.
    'role_shortnames' => [
        'student' => env('MOODLE_STUDENT_ROLE_SHORTNAME', 'student'),
        'editingteacher' => env('MOODLE_EDITINGTEACHER_ROLE_SHORTNAME', 'editingteacher'),
        'teacher' => env('MOODLE_TEACHER_ROLE_SHORTNAME', 'teacher'),
        'manager' => env('MOODLE_MANAGER_ROLE_SHORTNAME', 'manager'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sync bot auto-enrolment
    |--------------------------------------------------------------------------
    | Fixes the "Access control exception" on mod_assign_get_assignments
    | diagnosed this week: laravel_sync_bot (the webservice token's owning
    | Moodle account) had a SYSTEM-level role but no COURSE enrolment —
    | Moodle's mod_* functions require actual enrolment, not just a
    | capability, even for an otherwise privileged account. 0 = disabled
    | (no auto-enrol attempted) until MOODLE_SYNC_BOT_USER_ID is set to the
    | bot's real Moodle numeric user id (confirmed 4 in the sandbox).
    */
    'sync_bot_user_id' => (int) env('MOODLE_SYNC_BOT_USER_ID', 0),
    'sync_bot_role_id' => (int) env('MOODLE_SYNC_BOT_ROLE_ID', 0), // 0 = Moodle's editingteacher role, looked up (2026-11-25)

    'auto_sync_enabled' => (bool) env('MOODLE_AUTO_SYNC_ENABLED', true),

    'sync_cron_interval_minutes' => (int) env('MOODLE_SYNC_CRON_INTERVAL', 60),

    /*
    |--------------------------------------------------------------------------
    | Retry strategy for bulk/queued sync jobs
    |--------------------------------------------------------------------------
    */
    'retry' => [
        'max_attempts' => 3,
        'backoff' => [5, 30, 120], // seconds
    ],
];
