<?php

namespace App\Modules\Assessments\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncAssessment;
use App\Models\User;
use App\Modules\Assessments\Requests\UpdateAssessmentVisibilityRequest;
use App\Modules\Assessments\Services\AssessmentsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read/sync/visibility endpoints for assessments pulled in from Moodle
 * (`MoodleSyncAssessment`). Listing is open to any authenticated user;
 * syncing with Moodle and deleting are admin-only; toggling visibility is
 * admin or tutor.
 */
class AssessmentsController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesByMajorProgram;

    public function __construct(private readonly AssessmentsService $assessments)
    {
    }

    /** GET /assessments — paginated list, filterable by type/course/semester/visibility. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $paginator = $this->assessments->list($this->filters($request, $user), (int) $request->integer('page', 1), $this->limit($request));

        return response()->json([
            'data' => collect($paginator->items())->map(fn(MoodleSyncAssessment $a) => $this->serializeListItem($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    /** GET /assessments/{assessment} — single assessment with its full course/offering chain loaded. */
    public function show(Request $request, MoodleSyncAssessment $assessment): JsonResponse
    {
        $this->authenticatedUser($request);
        $assessment->load('course.courseOffering.course', 'course.courseOffering.semester', 'course.courseOffering.academicSession');

        return response()->json($this->serializeDetail($assessment));
    }

    /** GET /assessments/my — the calling student's own assessments. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->requireStudent($request);
        $paginator = $this->assessments->listForStudent($user, $this->filters($request, $user), (int) $request->integer('page', 1), $this->limit($request));

        return response()->json([
            'data' => collect($paginator->items())->map(fn(MoodleSyncAssessment $a) => $this->serializeListItem($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    /** GET /assessments/upcoming — the calling student's next N due assessments. */
    public function upcoming(Request $request): JsonResponse
    {
        $user = $this->requireStudent($request);
        $limit = min(max((int) $request->integer('limit', 10), 1), 100);
        $items = $this->assessments->upcomingForStudent($user, $limit);

        return response()->json(['data' => $items->map(fn(MoodleSyncAssessment $a) => $this->serializeListItem($a))->values()->all()]);
    }

    /** GET /assessments/course/{courseOfferingId} — all assessments for one course offering. */
    public function byCourse(Request $request, int $courseOfferingId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $items = $this->assessments->byCourseOffering($courseOfferingId, isVisible: $this->filters($request, $user)['isVisible']);

        return response()->json(['data' => $items->map(fn(MoodleSyncAssessment $a) => $this->serializeListItem($a))->values()->all()]);
    }

    /** GET /assessments/course/{courseOfferingId}/upcoming — same as byCourse, restricted to not-yet-due items. */
    public function byCourseUpcoming(Request $request, int $courseOfferingId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $items = $this->assessments->byCourseOffering($courseOfferingId, upcomingOnly: true, isVisible: $this->filters($request, $user)['isVisible']);

        return response()->json(['data' => $items->map(fn(MoodleSyncAssessment $a) => $this->serializeListItem($a))->values()->all()]);
    }

    /**
     * GET /assessments/ca-preview/{offeringId}?semesterId=&caMax= — admin
     * or tutor; read-only. semesterId is accepted and echoed back for the
     * frontend's own bookkeeping but not used to filter — a course
     * offering already implies exactly one semester, so
     * AssessmentsService::caPreview() only needs the offering id.
     */
    public function caPreview(Request $request, int $offeringId): JsonResponse
    {
        $this->requireAdminOrLecturer($request);

        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : null;
        $caMax = $request->filled('caMax') ? (float) $request->input('caMax') : 40.0;

        return response()->json(['data' => [
            'offeringId' => $offeringId,
            'semesterId' => $semesterId,
            'caMax' => $caMax,
            'students' => $this->assessments->caPreview($offeringId, $caMax),
        ]]);
    }

    /** POST /assessments/sync/{moodleCourseId} — pull one Moodle course's assessments into the local table. */
    public function sync(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json($this->assessments->syncCourse($moodleCourseId, $admin));
    }

    /** POST /assessments/sync — pull every synced course's assessments from Moodle. */
    public function syncAll(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json($this->assessments->syncAll($admin));
    }

    /** GET /assessments/sync/status — last-sync summary across all courses. */
    public function syncStatus(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json($this->assessments->syncStatus($this->resolveMajorProgramScopeIds($admin, $request)));
    }

    /** POST /assessments/sync/{moodleCourseId}/retry — re-attempt a failed sync for one course. */
    public function retrySync(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json($this->assessments->syncCourse($moodleCourseId, $admin));
    }

    /** PATCH /assessments/{assessment}/visibility — show/hide an assessment from students. */
    public function updateVisibility(UpdateAssessmentVisibilityRequest $request, MoodleSyncAssessment $assessment): JsonResponse
    {
        $user = $this->requireAdminOrLecturer($request);
        $updated = $this->assessments->updateVisibility($assessment, $request->boolean('isVisible'), $user);

        return response()->json([
            'id' => $updated->id,
            'isVisible' => $updated->is_visible,
            'updatedAt' => optional($updated->updated_at)?->toISOString(),
        ]);
    }

    /** DELETE /assessments/{assessment} — admin-only removal. */
    public function destroy(Request $request, MoodleSyncAssessment $assessment): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assessments->delete($assessment, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Reads the list-endpoint query filters (type, course, semester,
     * visibility, upcoming-only) off the request. Students get an implicit
     * `isVisible=true` default when they don't pass the param explicitly, so
     * hidden assessments never leak into their general listings; staff,
     * lecturers, and admins see everything by default.
     */
    private function filters(Request $request, User $user): array
    {
        $isVisible = $request->has('isVisible') ? $request->boolean('isVisible') : null;
        if ($isVisible === null) {
            $user->loadMissing('roles');
            if (! $user->hasAnyRole(['admin', 'tutor', 'staff'])) {
                $isVisible = true;
            }
        }

        return [
            'type' => $request->query('type'),
            // A42.1: `offeringId` was the long-documented (and silently ignored) name — accepted as an alias.
            'courseOfferingId' => $request->query('courseOfferingId') ?? $request->query('offeringId'),
            'semesterId' => $request->query('semesterId'),
            'isVisible' => $isVisible,
            'upcoming' => $request->boolean('upcoming'),
        ];
    }

    /** Clamps the requested page size to [1, 100], defaulting to 20. */
    private function limit(Request $request): int
    {
        return min(max((int) $request->integer('limit', 20), 1), 100);
    }

    /** Shapes one assessment for list responses — summary fields plus its parent course/offering context. */
    private function serializeListItem(MoodleSyncAssessment $a): array
    {
        return [
            'id' => $a->id,
            'assessmentType' => $a->assessment_type,
            'name' => $a->name,
            'description' => $a->description,
            'dueDate' => optional($a->due_date)?->toISOString(),
            'maxGrade' => $a->max_grade !== null ? (float) $a->max_grade : null,
            'isVisible' => $a->is_visible,
            // Added 2026-09-24 — the list response previously had no
            // identifying id per row at all, only course.code/title
            // strings; the real, already-working ?courseOfferingId=
            // filter (list()'s own whereHas('course', ...) — confirmed
            // correct, this endpoint was mis-tested with the wrong
            // param name, ?offeringId=, which Laravel silently ignores)
            // gave a caller no way to double-check a result set actually
            // matched what they asked for.
            'courseOfferingId' => $a->course?->course_offering_id,
            'course' => $a->course !== null && $a->course->courseOffering !== null ? [
                'code' => $a->course->courseOffering->course->code,
                'title' => $a->course->courseOffering->course->title,
                'semesterName' => $a->course->courseOffering->semester?->name,
            ] : null,
        ];
    }

    /** Shapes one assessment for the show endpoint — every field plus the full course/offering/semester/session chain. */
    private function serializeDetail(MoodleSyncAssessment $a): array
    {
        return [
            'id' => $a->id,
            'moodleSyncCourseId' => $a->moodle_sync_course_id,
            'moodleAssessmentId' => $a->moodle_assessment_id,
            'assessmentType' => $a->assessment_type,
            'name' => $a->name,
            'description' => $a->description,
            'dueDate' => optional($a->due_date)?->toISOString(),
            'maxGrade' => $a->max_grade !== null ? (float) $a->max_grade : null,
            'isVisible' => $a->is_visible,
            'lastSyncAt' => optional($a->last_sync_at)?->toISOString(),
            'createdAt' => optional($a->created_at)?->toISOString(),
            'updatedAt' => optional($a->updated_at)?->toISOString(),
            'course' => $a->course !== null ? [
                'id' => $a->course->id,
                'moodleCourseId' => $a->course->moodle_course_id,
                'moodleShortName' => $a->course->moodle_short_name,
                'moodleFullName' => $a->course->moodle_full_name,
                'courseOffering' => $a->course->courseOffering !== null ? [
                    'id' => $a->course->courseOffering->id,
                    'course' => ['code' => $a->course->courseOffering->course->code, 'title' => $a->course->courseOffering->course->title],
                    'semester' => ['name' => $a->course->courseOffering->semester?->name],
                    'academicSession' => ['name' => $a->course->courseOffering->academicSession?->name],
                ] : null,
            ] : null,
        ];
    }

    /** Guard clause: 401s if no authenticated user is on the request. */
    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the student role. */
    private function requireStudent(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('student'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin role. */
    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or tutor role. */
    private function requireAdminOrLecturer(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
