<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** "Only in LMS" rows matched to a portal enrolment are resolved as MATCHED_TO_PORTAL. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE moodle_enrollment_drift MODIFY resolution ENUM('RE_ENROLLED','UNENROLLED_IN_MOODLE','DISMISSED','AUTO_CLEARED','MATCHED_TO_PORTAL') NULL");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::table('moodle_enrollment_drift')->where('resolution', 'MATCHED_TO_PORTAL')->update(['resolution' => 'AUTO_CLEARED']);
        DB::statement("ALTER TABLE moodle_enrollment_drift MODIFY resolution ENUM('RE_ENROLLED','UNENROLLED_IN_MOODLE','DISMISSED','AUTO_CLEARED') NULL");
    }
};
