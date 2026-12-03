<?php

use Database\Seeders\ProgressionPermissions;
use Illuminate\Database\Migrations\Migration;

/**
 * Exam clearance permissions (docs/two-phase-progression/API_CONTRACTS.md §6)
 * reach existing installs here — deploys run migrations, never
 * PermissionSeeder. Same idempotent upsert + syncWithoutDetaching the
 * original 2026_09_27_000002 progression seeding migration uses, so re-running
 * it only adds the three new progression.exam_clearance.* rows and grants.
 */
return new class extends Migration
{
    public function up(): void
    {
        ProgressionPermissions::upsertCatalog();
        ProgressionPermissions::syncRoles();
    }

    public function down(): void
    {
        // Permissions are additive; intentionally not un-seeded on rollback.
    }
};
