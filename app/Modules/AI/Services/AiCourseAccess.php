<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Resolve course rights from portal enrollment and tutor assignment records, never client claims (2026-12-07). */
final class AiCourseAccess
{
    /**
     * A student enrolled in the offering, or a tutor assigned to it. Both are
     * checked (2026-12-21): one account can hold several roles and switch
     * between them, and a student-and-tutor account must reach the courses
     * it teaches as well as the ones it takes.
     */
    public function allows(User $user, int $offeringId): bool
    {
        $user->loadMissing('roles');
        $roles = $user->roles->pluck('name')->map(fn ($name) => strtolower($name));
        if ($roles->contains('student')) {
            $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
            if ($studentId !== null && DB::table('student_enrollments')->where('student_id', $studentId)->where('offering_id', $offeringId)->where('status', 'ENROLLED')->exists()) return true;
        }
        if ($roles->contains('tutor')) {
            $lecturerIds = DB::table('lecturers')->where('user_id', $user->id)->pluck('id');
            if ($lecturerIds->isNotEmpty() && DB::table('course_offering_lecturers')->where('offering_id', $offeringId)->whereIn('lecturer_id', $lecturerIds)->exists()) return true;
        }
        return false;
    }
}
