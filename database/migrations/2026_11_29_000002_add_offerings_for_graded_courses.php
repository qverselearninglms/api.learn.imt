<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grades with no course offering for their course and semester (2026-11-29):
 * results imported from the old portal for semesters that had no offering
 * here. Grade Management lists grades through offerings, so these were
 * hidden (Summary counted 306, All grades showed 144). Adds the offering:
 * CLOSED for semesters that have ended. Insert-only, safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $missing = DB::table('grades as g')->join('semesters as s', 's.id', '=', 'g.semester_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('course_offerings as o')
                ->whereColumn('o.course_id', 'g.course_id')->whereColumn('o.semester_id', 'g.semester_id'))
            ->select('g.course_id', 'g.semester_id', 's.academic_session_id', 's.end_date')->distinct()->get();

        foreach ($missing as $m) {
            DB::table('course_offerings')->insertOrIgnore([
                'course_id' => $m->course_id, 'academic_session_id' => $m->academic_session_id, 'semester_id' => $m->semester_id,
                'status' => $m->end_date !== null && strtotime((string) $m->end_date) < time() ? 'CLOSED' : 'OPEN',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Offerings may have registrations by now; left in place.
    }
};
