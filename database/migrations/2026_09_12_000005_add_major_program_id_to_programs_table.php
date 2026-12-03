<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Major-Program Scoping, SCHEMA_CHANGES.md §1. Nullable during migration —
 * every existing Program row gets major_program_id = null here; the
 * companion seed migration (2026_09_12_000007) backfills it from
 * program_category once the default MajorProgram rows exist. No behavior
 * change for any program that never gets assigned one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('department_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->index('major_program_id');
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
