<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Major-Program Scoping, README.md §4.A / SCHEMA_CHANGES.md §1. New,
 * first-class entity — administrative scope (who manages it, which
 * calendar/fee schedule it runs on), orthogonal to `program_category`
 * (structural shape: Level vs Session vs Cohort). A "Business School"
 * major program containing a DEGREE-shaped BSc is the case that proves
 * these can't be the same column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('major_programs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('moodle_root_category_id')->nullable();
            $this->auditColumns($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('major_programs');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
