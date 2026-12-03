<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\Department;
use App\Models\Academic\Program;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\User;

/**
 * Cross-program teaching (A49) §9 — the program ids a tutor/HOD/dean may
 * see and act on: programs whose curriculum contains an offering assigned
 * to the caller ("teaches"), plus every program in a department they head
 * or a faculty they lead ("heads"). Shared by TeachingScopeController and
 * every list endpoint that needs the same narrowing (StudentController
 * today; others per A49's consolidated checklist can reuse this too).
 */
class TeachingScopeResolver
{
    /** @return list<int> */
    public function programIds(User $user): array
    {
        $ids = collect();

        $user->loadMissing('lecturer');
        if ($user->lecturer !== null) {
            $courseIds = CourseOfferingLecturer::query()
                ->where('lecturer_id', $user->lecturer->id)
                ->with('offering')
                ->get()
                ->map(fn (CourseOfferingLecturer $l) => $l->offering?->course_id)
                ->filter()
                ->unique();

            if ($courseIds->isNotEmpty()) {
                $ids = $ids->merge(
                    Program::query()->whereHas('programCourses', fn ($q) => $q->whereIn('course_id', $courseIds))->pluck('id')
                );
            }
        }

        $leads = $user->leads();
        $departmentIds = collect($leads['departmentIds']);
        if ($leads['facultyIds'] !== []) {
            $departmentIds = $departmentIds->merge(Department::query()->whereIn('faculty_id', $leads['facultyIds'])->pluck('id'));
        }
        if ($departmentIds->isNotEmpty()) {
            $ids = $ids->merge(Program::query()->whereIn('department_id', $departmentIds->unique())->pluck('id'));
        }

        return $ids->unique()->values()->all();
    }
}
