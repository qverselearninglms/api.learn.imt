<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One active term (2026-11-25). Activating a session left the previous
 * session's semesters active (found live: 2025/2026 Second Semester still
 * active after 2026/2027 and its First Semester were activated). From now on
 * activation switches them off; this switches off the ones left behind: a
 * semester is never active while its session isn't.
 *
 * Only semesters of inactive sessions change. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('semesters')->where('is_active', true)
            ->whereIn('academic_session_id', DB::table('academic_sessions')->where('is_active', false)->select('id'))
            ->pluck('id')->all();
        if ($ids !== []) {
            DB::table('semesters')->whereIn('id', $ids)->update(['is_active' => false]);
            Log::info('Deactivated semesters of inactive sessions', ['semesterIds' => $ids]);
        }
    }

    public function down(): void
    {
        // Not reversible: which of them should be active again is a decision, not data.
    }
};
