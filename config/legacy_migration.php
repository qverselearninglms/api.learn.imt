<?php

/*
|--------------------------------------------------------------------------
| Legacy migration: odl.esut.api (old portal) -> this app
|--------------------------------------------------------------------------
| Read by app/Modules/LegacyMigration. Steps, order and the cut-over plan
| are in docs/legacy-migration/RUNBOOK.md. The super admin screen
| (/admin/legacy-migration in the frontend) starts every step.
*/

return [
    // Database connection (config/database.php) that points at the OLD DB.
    'connection' => env('LEGACY_DB_CONNECTION_NAME', 'legacy'),

    // How a web-started run is executed:
    //   process (default) - detached `php artisan odl:legacy-migrate ...`
    //                       (works with QUEUE_CONNECTION=sync, survives the request)
    //   inline            - inside the request (tests / local only)
    'runner' => env('LEGACY_MIGRATION_RUNNER', 'process'),
    // The CLI php that runs `artisan odl:legacy-migrate` in the background.
    // Inside a web request PHP_BINARY is the php-fpm binary (it cannot run
    // artisan), so outside the CLI use PHP_BINDIR/php - on cPanel that is
    // /opt/cpanel/ea-phpXX/root/usr/bin/php, the same build as the site.
    'php_binary' => env('LEGACY_MIGRATION_PHP_BINARY') ?: (
        PHP_SAPI === 'cli' && PHP_BINARY !== ''
            ? PHP_BINARY
            : (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php')
    ),

    // A run whose heartbeat is older than this is reported as dead.
    'stale_after_seconds' => (int) env('LEGACY_MIGRATION_STALE_AFTER', 300),

    // Rows read from the legacy DB per batch.
    'chunk' => (int) env('LEGACY_MIGRATION_CHUNK', 500),

    // Major program every imported ODL programme/student belongs to
    // (major_programs.code). ODL programmes are degree programmes.
    'major_program_code' => env('LEGACY_MAJOR_PROGRAM_CODE', 'DEGREE_PROGRAMMES'),

    // The session the old portal is currently running, written the way the
    // NEW app names sessions ("2025/2026"). Its tuition must bind to the real,
    // active "Tuition Fee" fee type so next payments are charged correctly.
    // Leave unset: the import then reads it from the old academic_sessions
    // table (the row flagged active). Set it only to override that.
    'current_session' => env('LEGACY_CURRENT_SESSION') ?: null,

    // Old users.program enum -> programs.degree_type / program_category.
    'program_types' => [
        'DEGREE' => ['degree_type' => 'BSc', 'category' => 'DEGREE', 'duration_years' => 4, 'min_credit_units' => 120],
        'PGD' => ['degree_type' => 'PGD', 'category' => 'POSTGRADUATE', 'duration_years' => 1, 'min_credit_units' => 30],
        'MSC' => ['degree_type' => 'MSc', 'category' => 'POSTGRADUATE', 'duration_years' => 2, 'min_credit_units' => 30],
        'PHD' => ['degree_type' => 'PhD', 'category' => 'POSTGRADUATE', 'duration_years' => 3, 'min_credit_units' => 30],
    ],
    'default_program_type' => 'DEGREE',

    // Optional fixed fee type ids. Leave null to resolve them the way the
    // admission stepper does (category, active, major program, then
    // institution-wide). Set these if your admission stages point at a
    // specific fee type.
    'fee_types' => [
        'APPLICATION' => env('LEGACY_FEE_TYPE_APPLICATION'),
        'ACCEPTANCE' => env('LEGACY_FEE_TYPE_ACCEPTANCE'),
        'TUITION' => env('LEGACY_FEE_TYPE_TUITION'),
    ],

    // Old payment_logs.payment_type (lower-cased, trimmed) -> fee category.
    'payment_types' => [
        'application fee' => 'APPLICATION',
        'application fee payment' => 'APPLICATION',
        'acceptance fee' => 'ACCEPTANCE',
        'acceptance fee payment' => 'ACCEPTANCE',
        'tuition fee' => 'TUITION',
        'tuition fee payment' => 'TUITION',
        'returning tuition fee payment' => 'TUITION',
        'returning tuition fee' => 'TUITION',
    ],
    // payment_logs.status values (lower-cased) that mean money was received.
    'paid_statuses' => ['paid', 'success', 'successful', 'completed'],

    // Values used when the old record has nothing for a required field.
    // Every use is recorded as a `warning` issue so it can be fixed later.
    'defaults' => [
        'date_of_birth' => '2000-01-01',
        'state_of_origin' => 'Enugu',
        'lga_of_origin' => 'Not provided',
        'address' => 'Not provided',
        'guardian_name' => 'Not provided',
        'guardian_phone' => '00000000000',
        'phone' => '00000000000',
        'gender' => 'FEMALE',
        'designation' => 'Tutor',
        'department_code' => 'ODLGEN',
        'faculty_code' => 'ODL',
    ],

    // People with no email get <reg-number-slug>@<domain> so the account can
    // exist (users.email is required). They sign in with their reg number.
    'placeholder_email_domain' => env('LEGACY_PLACEHOLDER_EMAIL_DOMAIN', 'students.odl.esut.local'),

    // Old role -> new role(s).
    'roles' => [
        'STUDENT' => ['student'],
        'TEACHER' => ['tutor'],
        'MANAGER' => ['admin'],
        'ADMIN' => ['admin'],
    ],
];
