<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §3. Generic self-referential
 * tree that either mirrors a real Faculty/Department/Program/Level/Semester
 * row (via one of the five nullable-unique backing FKs below) or exists as
 * a pure structural node with no backing table (e.g. a secondary school's
 * "Stream"/"Section", which has no dedicated model). This is what lets
 * Moodle category sync walk one uniform tree regardless of how deep or
 * irregular a given deployment's real hierarchy is — the depth-guessing
 * that broke MoodleSyncCategory's old entity_type/entity_id scheme is
 * exactly what this table exists to remove.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_units', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('type_id');
            $table->unsignedInteger('parent_id')->nullable();
            $table->string('name', 200);
            $table->integer('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->boolean('is_active')->default(true);

            // Mirror-node backing FKs — at most one populated per row.
            // Faculty/Department/Program/Semester are unique (one mirror
            // node per real row); Level is intentionally NOT unique since
            // one Level (e.g. "100 Level") is legitimately reused across
            // multiple Program branches in the tree.
            $table->unsignedInteger('faculty_id')->nullable()->unique();
            $table->unsignedInteger('department_id')->nullable()->unique();
            $table->unsignedInteger('program_id')->nullable()->unique();
            $table->unsignedInteger('level_id')->nullable();
            $table->unsignedInteger('semester_id')->nullable()->unique();

            $this->auditColumns($table);

            $table->foreign('type_id')->references('id')->on('academic_unit_types');
            // cascadeOnDelete, not nullOnDelete — api-v2.md's DELETE
            // /academic-structure/units/{id} documents "deletes the node
            // AND CASCADES TO CHILDREN". InnoDB supports a self-referential
            // cascade at arbitrary tree depth, so this is a plain DB-level
            // cascade, not something the controller needs to walk manually.
            $table->foreign('parent_id')->references('id')->on('academic_units')->cascadeOnDelete();
            $table->foreign('faculty_id')->references('id')->on('faculties')->cascadeOnDelete();
            $table->foreign('department_id')->references('id')->on('departments')->cascadeOnDelete();
            $table->foreign('program_id')->references('id')->on('programs')->cascadeOnDelete();
            $table->foreign('level_id')->references('id')->on('levels');
            $table->foreign('semester_id')->references('id')->on('semesters')->cascadeOnDelete();

            $table->index('type_id');
            $table->index('parent_id');
            $table->index('level_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_units');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
