<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Academic\Department;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cross-program teaching (A49) §9 — where a tutor, HOD or dean may look:
 * the major programs and programs they teach in (an assigned course
 * offering) or head (the department they lead, or every department of the
 * faculty they lead). super_admin/admin/director/bursary/staff aren't
 * meant to call this — they stay major-program scoped the existing way.
 */
class TeachingScopeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $user->loadMissing('lecturer');

        // programId => list<'teaches'|'heads'>
        $programReasons = [];

        if ($user->lecturer !== null) {
            $courseIds = CourseOfferingLecturer::query()
                ->where('lecturer_id', $user->lecturer->id)
                ->with('offering.course')
                ->get()
                ->map(fn (CourseOfferingLecturer $l) => $l->offering?->course_id)
                ->filter()
                ->unique();

            if ($courseIds->isNotEmpty()) {
                Program::query()
                    ->whereHas('programCourses', fn ($q) => $q->whereIn('course_id', $courseIds))
                    ->get(['id'])
                    ->each(function (Program $p) use (&$programReasons) {
                        $programReasons[$p->id]['teaches'] = true;
                    });
            }
        }

        $leads = $user->leads();
        $departmentIds = collect($leads['departmentIds']);
        if ($leads['facultyIds'] !== []) {
            $departmentIds = $departmentIds->merge(Department::query()->whereIn('faculty_id', $leads['facultyIds'])->pluck('id'));
        }
        $departmentIds = $departmentIds->unique();

        if ($departmentIds->isNotEmpty()) {
            Program::query()
                ->whereIn('department_id', $departmentIds)
                ->get(['id'])
                ->each(function (Program $p) use (&$programReasons) {
                    $programReasons[$p->id]['heads'] = true;
                });
        }

        if ($programReasons === []) {
            return response()->json(['data' => []]);
        }

        $programs = Program::query()->whereIn('id', array_keys($programReasons))->with('majorProgram')->get()->keyBy('id');

        $byMajorProgram = [];
        foreach ($programReasons as $programId => $reasons) {
            $program = $programs->get($programId);
            if ($program === null) {
                continue;
            }
            $majorProgramId = $program->major_program_id;
            if ($majorProgramId === null) {
                continue;
            }

            $byMajorProgram[$majorProgramId]['majorProgram'] ??= $program->majorProgram;
            $byMajorProgram[$majorProgramId]['reasons'] = array_unique(array_merge($byMajorProgram[$majorProgramId]['reasons'] ?? [], array_keys($reasons)));
            $byMajorProgram[$majorProgramId]['programs'][] = ['id' => $program->id, 'name' => $program->name, 'reasons' => array_keys($reasons)];
        }

        $data = collect($byMajorProgram)->map(function (array $row, int $majorProgramId) {
            /** @var MajorProgram|null $mp */
            $mp = $row['majorProgram'];

            return [
                'majorProgramId' => $majorProgramId,
                'majorProgramName' => $mp?->name,
                'reasons' => array_values($row['reasons']),
                'programs' => $row['programs'],
            ];
        })->values()->all();

        return response()->json(['data' => $data]);
    }
}
