<?php

use Database\Seeders\PaymentRoutingPermissions;
use Illuminate\Database\Migrations\Migration;

/** Runs the permission seeding on deploy, same pattern as the progression.* and results.* permission migrations. */
return new class extends Migration
{
    public function up(): void
    {
        PaymentRoutingPermissions::upsertCatalog();
        PaymentRoutingPermissions::syncRoles();
    }

    public function down(): void
    {
        // Permissions are additive; intentionally not un-seeded on rollback.
    }
};
