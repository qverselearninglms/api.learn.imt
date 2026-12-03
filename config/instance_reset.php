<?php

/**
 * Instance reset (proposal, 2026-10-05) §3 — the server env flag. Off by
 * default. While off, every route still answers reads (status, groups, run
 * history); every action (preview, run, lock) returns 409 RESET_DISABLED.
 * Set only on the copy being prepared for a new institution, never on a
 * live deployment — README.md §7's runbook steps 4 and 10.
 */
return [
    'enabled' => (bool) env('INSTANCE_RESET_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Protected Moodle users
    |--------------------------------------------------------------------------
    | Never deleted in Moodle, even if they appear in moodle_sync_users:
    | Moodle's own guest (1) and first-install admin (2) accounts, the
    | webservice token's own user (config('moodle.sync_bot_user_id')), plus
    | any additional site admin ids an operator configures here
    | (comma-separated MOODLE_PROTECTED_USER_IDS).
    */
    'moodle_protected_user_ids' => array_values(array_filter(array_map(
        'intval',
        array_filter(explode(',', (string) env('MOODLE_PROTECTED_USER_IDS', '')))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Dead-worker detection (BACKEND_HANDOFF.md §2.4)
    |--------------------------------------------------------------------------
    */
    'running_heartbeat_timeout_minutes' => 10,
    'queued_timeout_minutes' => 5,

    /*
    |--------------------------------------------------------------------------
    | Backup
    |--------------------------------------------------------------------------
    | A private disk — never storage/app/public or anything web-served
    | (BACKEND_HANDOFF.md §7). Add a matching entry to config/filesystems.php
    | ('instance_reset_backups') pointing at a non-public path before this
    | feature is used for real.
    */
    'backup_disk' => env('INSTANCE_RESET_BACKUP_DISK', 'instance_reset_backups'),

    'preview_ttl_minutes' => 10,
];
