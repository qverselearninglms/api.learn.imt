<?php

use Database\Seeders\ProgressionPermissions;
use Illuminate\Database\Migrations\Migration;

/** Runs the permission seeding on deploy, same pattern as the results.* permission migrations. */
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
