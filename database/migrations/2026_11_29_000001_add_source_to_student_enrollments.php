<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a course registration came from (2026-11-29). HISTORY = built from
 * the programme's curriculum for a past session with no records (Student
 * Records > Build registrations from curriculum): it records what the
 * student took, and is never sent to Moodle (each course has one Moodle
 * course for every session, so it would put them in this session's class).
 * Null for everything else. Nullable column only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_enrollments', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('student_enrollments', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
