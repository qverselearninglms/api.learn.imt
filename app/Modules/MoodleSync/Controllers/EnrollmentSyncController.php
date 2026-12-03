<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnrollmentSyncController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesByMajorProgram;

    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);

        $query = MoodleSyncEnrollment::query()->with('enrollment.student.user', 'syncCourse.courseOffering.course');
        if ($request->filled('status')) {
            $query->where('sync_status', $request->string('status'));
        }
        // A36: anchored on the student's own program, like GET /admin/enrollments (A14).
        $this->applyMajorProgramScope($query, $user, 'enrollment.student.program', $request);

        return response()->json(['data' => $query->orderByDesc('id')->get()->map(fn(MoodleSyncEnrollment $e) => $this->serialize($e))->values()->all()]);
    }

    public function errors(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => MoodleSyncEnrollment::query()->with('enrollment.student.user', 'syncCourse.courseOffering.course')->where('sync_status', 'FAILED')->orderByDesc('id')->get()->map(fn(MoodleSyncEnrollment $e) => $this->serialize($e))->values()->all()]);
    }

    public function push(Request $request, int $enrollmentId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushEnrollment($enrollmentId, $admin);

        return response()->json($this->serialize($mapping), Response::HTTP_CREATED);
    }

    public function pushAll(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pushAllPendingEnrollments($admin)], Response::HTTP_CREATED);
    }

    public function pull(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullEnrollments($moodleCourseId, $admin)], Response::HTTP_CREATED);
    }

    private function serialize(MoodleSyncEnrollment $e): array
    {
        $student = $e->relationLoaded('enrollment') ? $e->enrollment?->student : null;
        $studentUser = $student?->user;
        $course = $e->relationLoaded('syncCourse') ? $e->syncCourse?->courseOffering?->course : null;

        return [
            'id' => $e->id,
            'enrollmentId' => $e->enrollment_id,
            'studentName' => $studentUser !== null ? trim("{$studentUser->first_name} {$studentUser->last_name}") : null,
            'courseCode' => $course?->code,
            'moodleSyncUserId' => $e->moodle_sync_user_id,
            'moodleSyncCourseId' => $e->moodle_sync_course_id,
            'moodleEnrollmentId' => $e->moodle_enrollment_id,
            'syncStatus' => $e->sync_status,
            'syncDirection' => $e->sync_direction,
            'lastSyncAt' => optional($e->last_sync_at)?->toISOString(),
            'syncError' => $e->sync_error,
        ];
    }
}
