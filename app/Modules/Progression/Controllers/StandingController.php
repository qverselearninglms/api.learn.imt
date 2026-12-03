<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Progression\Services\CarryoverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Session promotion (A47) — standing history, debt overrides, outstanding courses; admin and /me variants. */
class StandingController extends ProgressionBaseController
{
    public function __construct(private readonly CarryoverService $carryovers, private readonly AuditService $audit)
    {
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->need($request, 'standings.view');
        $student = Student::query()->with('program')->findOrFail($studentId);
        $this->assertMajorProgramInScope($user, $student->program?->major_program_id);

        return response()->json(['data' => $this->history($student)]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->needStudentSelf($request);

        return response()->json(['data' => $this->history($user->student)]);
    }

    public function outstandingCoursesByStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->need($request, 'standings.view');
        /** @var Student $student */
        $student = Student::query()->with(['program', 'currentLevel'])->findOrFail($studentId);
        $this->assertMajorProgramInScope($user, $student->program?->major_program_id);

        return response()->json(['data' => $this->outstanding($student)]);
    }

    public function meOutstandingCourses(Request $request): JsonResponse
    {
        $user = $this->needStudentSelf($request);
        $user->student->loadMissing(['program', 'currentLevel']);

        return response()->json(['data' => $this->outstanding($user->student)]);
    }

    public function setDebtOverride(Request $request, int $standingId): JsonResponse
    {
        $user = $this->need($request, 'standings.debt_override');
        /** @var StudentSessionStanding $standing */
        $standing = StudentSessionStanding::query()->with('program')->findOrFail($standingId);
        $this->assertMajorProgramInScope($user, $standing->program?->major_program_id);

        $data = $request->validate(['reason' => ['required', 'string']]);
        $standing->update(['debt_override_by' => $user->id, 'debt_override_at' => now(), 'debt_override_reason' => $data['reason']]);

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'StudentSessionStanding', 'entityId' => $standing->id, 'newValues' => ['debt_override_reason' => $data['reason']]]);

        return response()->json(['data' => $this->serializeStanding($standing->fresh())]);
    }

    public function clearDebtOverride(Request $request, int $standingId): JsonResponse
    {
        $user = $this->need($request, 'standings.debt_override');
        /** @var StudentSessionStanding $standing */
        $standing = StudentSessionStanding::query()->with('program')->findOrFail($standingId);
        $this->assertMajorProgramInScope($user, $standing->program?->major_program_id);

        $standing->update(['debt_override_by' => null, 'debt_override_at' => null, 'debt_override_reason' => null]);
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'StudentSessionStanding', 'entityId' => $standing->id, 'newValues' => ['debt_override' => null]]);

        return response()->json(['data' => $this->serializeStanding($standing->fresh())]);
    }

    private function history(?Student $student): array
    {
        abort_if($student === null, Response::HTTP_NOT_FOUND, 'This user has no student record.');

        return StudentSessionStanding::query()
            ->where('student_id', $student->id)
            ->with(['academicSession', 'program', 'level', 'nextLevel', 'decidedBy'])
            ->orderByDesc('academic_session_id')
            ->get()
            ->map(fn (StudentSessionStanding $s) => $this->serializeStanding($s))
            ->values()
            ->all();
    }

    private function outstanding(Student $student): array
    {
        $policy = PromotionPolicy::forMajorProgram((int) $student->program?->major_program_id);

        return $this->carryovers->outstandingCourses($student, $policy)->map(fn (array $row) => [
            'course' => ['id' => $row['course']->id, 'code' => $row['course']->code, 'title' => $row['course']->title, 'credit_units' => $row['course']->credit_units, 'curriculum_semester' => $row['course']->curriculum_semester],
            'offering_id' => $row['offeringId'],
            'reason' => $row['reason'],
            'last_attempt_session' => $row['lastAttemptSession'],
            'locked' => $row['locked'],
            'offering_missing' => $row['offeringMissing'],
        ])->values()->all();
    }

    private function serializeStanding(StudentSessionStanding $s): array
    {
        return \App\Modules\Progression\Support\StandingSerializer::toArray($s);
    }
}
