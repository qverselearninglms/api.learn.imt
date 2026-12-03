<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncLecturerAssignment;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Direct request, 2026-09-23 (sandbox/tutor-moodle-sync/API_CONTRACTS.md
 * §3, "Retryable error visibility") — "reuse the existing Enrollment
 * Sync - Errors pattern for tutor-assignment sync failures too... an
 * admin should be able to see '3 tutor assignments failed to sync to
 * Moodle' the same way they can already see failed student enrolments
 * today, and retry from the same place." Mirrors
 * EnrollmentSyncController exactly, minus a pull() action — a lecturer
 * assignment is portal-owned in one direction only, there's nothing to
 * pull from Moodle's side the way student enrolments can be.
 */
class LecturerAssignmentSyncController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = MoodleSyncLecturerAssignment::query()->with('offeringLecturer.lecturer.user', 'syncCourse.courseOffering.course');
        if ($request->filled('status')) {
            $query->where('sync_status', $request->string('status'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()->map(fn(MoodleSyncLecturerAssignment $a) => $this->serialize($a))->values()->all()]);
    }

    public function errors(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => MoodleSyncLecturerAssignment::query()->with('offeringLecturer.lecturer.user', 'syncCourse.courseOffering.course')->where('sync_status', 'FAILED')->orderByDesc('id')->get()->map(fn(MoodleSyncLecturerAssignment $a) => $this->serialize($a))->values()->all()]);
    }

    public function push(Request $request, int $offeringLecturerId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushLecturerAssignment($offeringLecturerId, $admin);

        return response()->json($this->serialize($mapping), Response::HTTP_CREATED);
    }

    private function serialize(MoodleSyncLecturerAssignment $a): array
    {
        $lecturer = $a->relationLoaded('offeringLecturer') ? $a->offeringLecturer?->lecturer : null;
        $lecturerUser = $lecturer?->user;
        $course = $a->relationLoaded('syncCourse') ? $a->syncCourse?->courseOffering?->course : null;

        return [
            'id' => $a->id,
            'offeringLecturerId' => $a->offering_lecturer_id,
            'lecturerName' => $lecturerUser !== null ? trim("{$lecturerUser->first_name} {$lecturerUser->last_name}") : null,
            'courseCode' => $course?->code,
            'moodleSyncUserId' => $a->moodle_sync_user_id,
            'moodleSyncCourseId' => $a->moodle_sync_course_id,
            'moodleEnrollmentId' => $a->moodle_enrollment_id,
            'syncStatus' => $a->sync_status,
            'syncDirection' => $a->sync_direction,
            'lastSyncAt' => optional($a->last_sync_at)?->toISOString(),
            'syncError' => $a->sync_error,
        ];
    }
}
