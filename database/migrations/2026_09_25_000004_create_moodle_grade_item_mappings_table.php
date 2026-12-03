<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** C3/C5 — how each Moodle grade item of a synced course counts (CA / EXAM / EXCLUDED / UNMAPPED). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moodle_grade_item_mappings', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('moodle_sync_course_id');
            $table->unsignedInteger('moodle_grade_item_id');
            $table->string('item_name', 255);
            $table->string('item_idnumber', 100)->nullable();
            $table->string('category_idnumber', 100)->nullable();
            $table->decimal('grade_max', 8, 2)->default(0);
            $table->enum('component', ['CA', 'EXAM', 'EXCLUDED', 'UNMAPPED'])->default('UNMAPPED');
            $table->enum('source', ['IDNUMBER', 'CATEGORY', 'MANUAL'])->nullable();
            $table->unsignedInteger('mapped_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['moodle_sync_course_id', 'moodle_grade_item_id'], 'mgim_course_item_unique');
            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->foreign('mapped_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_grade_item_mappings');
    }
};
