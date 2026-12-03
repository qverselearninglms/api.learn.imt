<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admission session correction (2026-11-25). students.entry_session_id is an
 * admin's correction of the session a student was admitted into, used ahead
 * of their admission record (ActiveTermResolver::entrySession()). Null =
 * no correction: the admission record decides, as before.
 *
 * Adds one nullable column; no row is touched. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('students', 'entry_session_id')) {
            return;
        }
        Schema::table('students', function (Blueprint $table) {
            $table->unsignedInteger('entry_session_id')->nullable()->after('admission_id');
            $table->foreign('entry_session_id')->references('id')->on('academic_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('students', 'entry_session_id')) {
            return;
        }
        Schema::table('students', function (Blueprint $table) {
            $table->dropForeign(['entry_session_id']);
            $table->dropColumn('entry_session_id');
        });
    }
};
