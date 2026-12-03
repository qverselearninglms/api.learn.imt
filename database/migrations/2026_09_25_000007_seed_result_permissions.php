<?php

use Database\Seeders\ResultPermissions;
use Illuminate\Database\Migrations\Migration;

/** Results-from-Moodle C6 — idempotent; re-runnable via the seeder too. */
return new class extends Migration
{
    public function up(): void
    {
        ResultPermissions::upsertCatalog();
        ResultPermissions::syncRoles();
    }

    public function down(): void
    {
        // Permission rows are left in place; rolling back must not strip access.
    }
};
