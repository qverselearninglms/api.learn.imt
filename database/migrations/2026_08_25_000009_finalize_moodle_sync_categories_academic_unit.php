<?php

use App\Modules\Academic\Services\AcademicUnitMirrorService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §4/§10. Finishes the
 * moodle_sync_categories breaking change started in the previous
 * migration: mirrors every legacy Faculty/Department/Program/Level/
 * Semester into academic_units and backfills academic_unit_id, THEN
 * (only if every row resolved) drops the legacy entity_type/entity_id
 * columns and makes academic_unit_id required + unique.
 *
 * The reference package (portal-laravel.zip) splits this into "run
 * migrations up to ...000009, run a console command by hand, then run
 * the rest" — safe for a manual deploy, but this app's deploy.sh runs
 * `php artisan migrate --force` unattended on every push to develop
 * (scripts/deploy.sh:142), with no gap for a human to run a command in
 * between. So the mirror-and-backfill runs INSIDE this migration's up(),
 * and the migration aborts loudly (not partially) if any
 * MoodleSyncCategory row can't be resolved — that is strictly safer for
 * an unattended pipeline than either silently dropping unmapped rows'
 * data or leaving the schema half-migrated.
 */
return new class extends Migration
{
    public function up(): void
    {
        $result = app(AcademicUnitMirrorService::class)->mirror();

        if ($result['unmappedCategoryIds'] !== []) {
            $ids = implode(', ', $result['unmappedCategoryIds']);
            throw new RuntimeException(
                "Cannot finalize moodle_sync_categories: no AcademicUnit mirror found for MoodleSyncCategory row(s) [{$ids}]. ".
                'Resolve these manually (e.g. via php artisan academic-structure:mirror-legacy, or by fixing the source Faculty/Department/Program/Level/Semester row) before re-deploying.'
            );
        }

        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropUnique(['entity_type', 'entity_id']);
            $table->dropColumn(['entity_type', 'entity_id']);

            $table->unsignedInteger('academic_unit_id')->nullable(false)->change();
            $table->unique('academic_unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropUnique(['academic_unit_id']);
            $table->unsignedInteger('academic_unit_id')->nullable()->change();

            $table->string('entity_type', 30)->nullable()->after('id');
            $table->unsignedInteger('entity_id')->nullable()->after('entity_type');
        });

        // entity_type/entity_id are restored empty (nullable) — this
        // migration's down() is a schema-shape rollback, not a full data
        // un-migration; re-populating them from academic_unit_id would need
        // the reverse of AcademicUnitMirrorService, which the old columns'
        // (entity_type, entity_id) unique constraint can't safely support
        // for rows created after this migration ran (no guaranteed 1:1 back
        // to a single entity type).
    }
};
