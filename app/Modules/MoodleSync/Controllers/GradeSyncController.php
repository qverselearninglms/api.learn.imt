<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read/pull endpoints for grades synced in from Moodle
 * (`MoodleSyncGrade`). Pulling from Moodle and the unfiltered list are
 * admin-only; per-student/per-course views and "my grades" are scoped to
 * whoever's allowed to see that slice.
 */
class GradeSyncController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    /** GET /moodle-sync/grades — admin-only, every synced grade, filterable by course offering/user. */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = MoodleSyncGrade::query()->with('course.courseOffering.course', 'syncUser.user.student');
        if ($request->filled('courseOfferingId')) {
            $query->whereHas('course', fn($q) => $q->where('course_offering_id', $request->integer('courseOfferingId')));
        }
        if ($request->filled('userId')) {
            $query->whereHas('syncUser', fn($q) => $q->where('user_id', $request->integer('userId')));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()->map(fn(MoodleSyncGrade $g) => $this->serialize($g))->values()->all()]);
    }

    /** GET /moodle-sync/grades/student/{userId} — admin, or the user themselves. */
    public function byStudent(Request $request, int $userId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin') || $user->id === $userId, Response::HTTP_FORBIDDEN, 'You are not allowed to view this data.');

        $syncUser = MoodleSyncUser::query()->where('user_id', $userId)->first();
        $grades = $syncUser !== null
            ? MoodleSyncGrade::query()->with('course.courseOffering.course')->where('moodle_sync_user_id', $syncUser->id)->get()
            : collect();

        return response()->json(['data' => $grades->map(fn(MoodleSyncGrade $g) => $this->serialize($g))->values()->all()]);
    }

    /** GET /moodle-sync/grades/course/{courseOfferingId} — admin or tutor. */
    public function byCourse(Request $request, int $courseOfferingId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to view this data.');

        $grades = MoodleSyncGrade::query()
            ->with('course.courseOffering.course', 'syncUser.user.student')
            ->whereHas('course', fn($q) => $q->where('course_offering_id', $courseOfferingId))
            ->get();

        return response()->json(['data' => $grades->map(fn(MoodleSyncGrade $g) => $this->serialize($g))->values()->all()]);
    }

    /** GET /moodle-sync/grades/my — student-only, the caller's own grades. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('student'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');
        $grades = $this->sync->getMyGrades($user);

        return response()->json(['data' => collect($grades)->map(fn(MoodleSyncGrade $g) => $this->serialize($g))->values()->all()]);
    }

    /** POST /moodle-sync/grades/pull/{moodleCourseId} — admin-only, pull one Moodle course's grades in. */
    public function pull(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullGrades($moodleCourseId, $admin)], Response::HTTP_CREATED);
    }

    /** POST /moodle-sync/grades/pull — admin-only, pull every synced course's grades in. */
    public function pullAll(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullAllGrades($admin)], Response::HTTP_CREATED);
    }

    /** Shapes one synced grade for API responses. */
    private function serialize(MoodleSyncGrade $g): array
    {
        // Added 2026-09-24 — GET /moodle-sync/grades/course/:offeringId
        // (and the plain admin list) had no way to tell which student a
        // row belonged to at all once more than one student's items came
        // back together — confirmed no studentId/user field existed
        // anywhere in this response, only course/item fields. Resolved
        // via syncUser -> User -> Student (the portal identity a
        // MoodleSyncUser mirrors), not from Moodle's own grade payload,
        // which carries no portal-side id.
        $portalUser = $g->relationLoaded('syncUser') ? $g->syncUser?->user : null;

        return [
            'id' => $g->id,
            'itemName' => $g->item_name,
            'grade' => $g->grade !== null ? (float) $g->grade : null,
            'maxGrade' => $g->max_grade !== null ? (float) $g->max_grade : null,
            'feedback' => $g->feedback,
            'gradedAt' => optional($g->graded_at)?->toISOString(),
            'studentId' => $portalUser?->id,
            'student' => $portalUser !== null ? [
                'userId' => $portalUser->id,
                'matricNumber' => $portalUser->student?->matric_number,
                'firstName' => $portalUser->first_name,
                'lastName' => $portalUser->last_name,
            ] : null,
            'course' => $g->relationLoaded('course') && $g->course !== null ? [
                'moodleShortName' => $g->course->moodle_short_name,
                'moodleFullName' => $g->course->moodle_full_name,
                'courseOffering' => $g->course->courseOffering !== null ? [
                    'course' => ['code' => $g->course->courseOffering->course->code, 'title' => $g->course->courseOffering->course->title],
                ] : null,
            ] : null,
        ];
    }
}
