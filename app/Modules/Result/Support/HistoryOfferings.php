<?php

namespace App\Modules\Result\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A course offering for a course in a semester, created when a grade or a
 * history registration needs one (2026-11-29). Grades are only listed under
 * Grade Management through an offering, so imported results with none were
 * hidden. Past semesters get a CLOSED offering; nothing goes to Moodle.
 */
final class HistoryOfferings
{
    /** @return array{0: int, 1: bool} [offering id, created] */
    public static function ensure(int $courseId, int $semesterId): array
    {
        $id = DB::table('course_offerings')->where('course_id', $courseId)->where('semester_id', $semesterId)->value('id');
        if ($id !== null) {
            return [(int) $id, false];
        }
        $sem = DB::table('semesters')->where('id', $semesterId)->first(['academic_session_id', 'end_date']);
        DB::table('course_offerings')->insertOrIgnore([
            'course_id' => $courseId, 'academic_session_id' => $sem->academic_session_id, 'semester_id' => $semesterId,
            'status' => $sem->end_date !== null && Carbon::parse($sem->end_date)->isPast() ? 'CLOSED' : 'OPEN',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [(int) DB::table('course_offerings')->where('course_id', $courseId)->where('semester_id', $semesterId)->value('id'), true];
    }
}
