<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A course group can be required only of students admitted from a given
 * session on (2026-11-29): Digital Orientation started in 2025/2026, so
 * students admitted earlier are exempt. Null = everyone. Nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_groups', function (Blueprint $table) {
            $table->unsignedInteger('required_from_session_id')->nullable()->after('required_for_direct_entry');
            $table->foreign('required_from_session_id')->references('id')->on('academic_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('course_groups', function (Blueprint $table) {
            $table->dropForeign(['required_from_session_id']);
            $table->dropColumn('required_from_session_id');
        });
    }
};
