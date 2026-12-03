<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `schema.prisma`'s Permission model has no `module` field, but the user
 * explicitly requested it be added to POST /auth/permissions' payload (e.g.
 * {"resource":"results","action":"view.own","module":"academics",...}) so
 * permissions can be grouped by owning module — a deliberate deviation, not
 * a spec gap. Column is added nullable first and backfilled before being
 * tightened to NOT NULL via raw SQL, since doctrine/dbal (needed for
 * Blueprint::change()) isn't installed and this environment has no network
 * access to add it — same pattern as
 * 2026_07_29_152259_alter_admissions_matric_number_nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permissions', function (Blueprint $table) {
            $table->string('module', 100)->nullable()->after('action');
        });

        DB::table('permissions')
            ->where('resource', 'like', 'auth.%')
            ->update(['module' => 'auth']);

        DB::table('permissions')
            ->whereNull('module')
            ->update(['module' => 'users']);

        DB::statement('ALTER TABLE permissions MODIFY module VARCHAR(100) NOT NULL');
    }

    public function down(): void
    {
        Schema::table('permissions', function (Blueprint $table) {
            $table->dropColumn('module');
        });
    }
};
