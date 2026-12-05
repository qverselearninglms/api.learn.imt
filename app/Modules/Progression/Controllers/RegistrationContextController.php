<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\Course\CoursePrerequisite;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Models\Result\Grade;
use App\Modules\Admission\Services\EntryLevelResolver;
use App\Modules\Progression\Services\CarryoverService;
use App\Modules\Progression\Services\RegistrationGateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Session promotion (A47) §10 — GET /me/registration-context. */
class RegistrationContextController extends ProgressionBaseController
{
    public function __construct(
        private readonly RegistrationGateService $gate,
        private readonly CarryoverService $carryovers,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $user = $this->needStudentSelf($request);
        $student = $user->student->loadMissing(['program', 'currentLevel', 'currentCohort']);

        // B19.4 — the contract expects the backend to resolve the current semester when omitted,
        // not require it. Falls back to the student's own major program's active semester.
        $semesterId = $request->integer('semester_id');
        if ($semesterId <= 0) {
            // 2026-11-25: the student's own term (ActiveTermResolver::studentTerm()):
            // a new student registers in their admission session's first
            // semester, even while the previous session runs its second. This
            // page used to take the active semester directly and showed new
            // students the running session's second-semester courses.
            $semesterId = app(\App\Modules\Academic\Services\ActiveTermResolver::class)->studentTerm($student)['semester']?->id;
        }
        if ($semesterId === null || $semesterId <= 0) {
            $semesterId = Semester::query()
                ->where('is_active', true)
                ->whereHas('academicSession', fn ($q) => $q->where('major_program_id', $student->program?->major_program_id)->where('is_active', true))
                ->value('id');
            abort_if($semesterId === null, Response::HTTP_NOT_FOUND, 'No active semester found for your program — pass semester_id explicitly.');
        }

        /** @var Semester $semester */
        $semester = Semester::query()->with('academicSession')->findOrFail($semesterId);
        $policy = PromotionPolicy::forMajorProgram((int) $student->program?->major_program_id);

        $standing = StudentSessionStanding::query()->where('student_id', $student->id)->where('academic_session_id', $semester->academic_session_id)->where('state', 'OPEN')->first();
        $previousStanding = StudentSessionStanding::query()
            ->where('student_id', $student->id)
            ->where('state', 'FINALIZED')
            ->whereHas('academicSession', fn ($q) => $q->where('start_date', '<', $semester->academicSession->start_date))
            ->orderByDesc('academic_session_id')
            ->first();

        $gate = $this->gate->gate($student, $semester, $standing, $policy);
        $outstanding = $this->carryovers->outstandingCourses($student, $policy, $semester);

        $registeredOfferingIds = StudentEnrollment::query()->where('student_id', $student->id)->where('semester_id', $semester->id)->where('status', 'ENROLLED')->pluck('offering_id');

        $levelCourses = $this->levelCourses($student, $semester);

        return response()->json(['data' => [
            'semester' => [
                'id' => $semester->id, 'name' => $semester->name,
                'session' => ['id' => $semester->academicSession->id, 'name' => $semester->academicSession->name],
                'registration_start' => optional($semester->registration_start)?->toISOString(),
                'registration_end' => optional($semester->registration_end)?->toISOString(),
                'is_open' => $semester->registration_start === null || $semester->registration_end === null
                    ? true
                    : now()->between($semester->registration_start, $semester->registration_end),
            ],
            'standing' => $standing !== null ? $this->standing($standing) : null,
            // 2026-11-25: the student's own level and programme from their
            // student record. A session standing is only written by the
            // promotion run, so a new student has none and the page said
            // "Your level isn't set yet" although the level was set.
            'student' => [
                'level' => $student->currentLevel !== null ? ['id' => $student->currentLevel->id, 'name' => $student->currentLevel->name] : null,
                'program' => $student->program !== null ? ['id' => $student->program->id, 'name' => $student->program->name] : null,
                // 2026-12-05: certificate students have a cohort instead of a level.
                'cohort' => $student->currentCohort !== null ? ['id' => $student->currentCohort->id, 'code' => $student->currentCohort->code, 'name' => $student->currentCohort->name] : null,
            ],
            'previous_standing' => $previousStanding !== null ? $this->standing($previousStanding) : null,
            'gate' => $gate,
            'carryover_courses' => $outstanding->map(fn (array $row) => [
                'course' => ['id' => $row['course']->id, 'code' => $row['course']->code, 'title' => $row['course']->title, 'credit_units' => $row['course']->credit_units, 'curriculum_semester' => $row['course']->curriculum_semester],
                'offering_id' => $row['offeringId'],
                'reason' => $row['reason'],
                'last_attempt_session' => $row['lastAttemptSession'],
                'locked' => $row['locked'],
                'offering_missing' => $row['offeringMissing'],
            ])->values()->all(),
            'level_courses' => $levelCourses,
            'limits' => ['max_units' => $policy->max_credit_units_per_semester, 'min_units' => $policy->min_credit_units_per_semester],
            'registered_offering_ids' => $registeredOfferingIds->values()->all(),
        ]]);
    }

    /**
     * The full standing (2026-12-03), as the standings screens return it.
     * The short form this sent before failed the registration page's check
     * for every student with a session record ("Couldn't load your session
     * registration details").
     */
    private function standing(StudentSessionStanding $s): array
    {
        return \App\Modules\Progression\Support\StandingSerializer::toArray($s);
    }

    private function levelCourses($student, Semester $semester): array
    {
        // 2026-12-05: certificate and foundational programmes (and session-only
        // major programmes) keep no per-student level (EntryLevelResolver::
        // usesLevels()), so their students saw no courses at all. They get
        // their whole programme curriculum offered this semester instead.
        $byLevel = EntryLevelResolver::usesLevels($student->program);
        if ($byLevel && $student->currentLevel?->numeric_value === null) {
            return [];
        }

        // B21 — this used to filter offerings by level_id alone, which returns every course at
        // that level across every program (and every major program) sharing the same level row.
        // level_courses must be the student's OWN program curriculum, never a system-wide list.
        $requiredByCourseId = \App\Models\Course\ProgramCourse::query()
            ->where('program_id', $student->program_id)
            ->when($byLevel, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('level_id', $student->current_level_id)))
            ->pluck('is_required', 'course_id');

        if ($requiredByCourseId->isEmpty()) {
            return [];
        }

        $offerings = CourseOffering::query()
            ->where('semester_id', $semester->id)
            ->whereIn('course_id', $requiredByCourseId->keys())
            ->with('course')
            ->get();

        $passedCourseIds = Grade::query()->where('student_id', $student->id)->where('status', 'PUBLISHED')->where('grade_point', '>', 0)->pluck('course_id');

        return $offerings->map(function (CourseOffering $o) use ($passedCourseIds, $requiredByCourseId) {
            $prereqIds = CoursePrerequisite::query()->where('course_id', $o->course_id)->pluck('prerequisite_id');
            $missing = $prereqIds->diff($passedCourseIds);

            return [
                'course' => ['id' => $o->course->id, 'code' => $o->course->code, 'title' => $o->course->title, 'credit_units' => $o->course->credit_units, 'course_type' => $o->course->course_type, 'curriculum_semester' => $o->course->curriculum_semester],
                'offering_id' => $o->id,
                'is_required' => (bool) ($requiredByCourseId[$o->course_id] ?? true),
                'prerequisites_met' => $missing->isEmpty(),
                'missing_prerequisites' => $missing->values()->all(),
            ];
        })->values()->all();
    }
}
