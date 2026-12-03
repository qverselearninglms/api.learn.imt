<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\PushBulkCoursesRequest;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CourseSyncController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesByMajorProgram;
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);

        $query = MoodleSyncCourse::query()->with('courseOffering.course')->orderByDesc('id');
        if ($request->filled('status')) {
            $query->where('sync_status', $request->string('status'));
        }
        // A36: a synced course's major program = its offering's academic session's.
        $this->applyMajorProgramScope($query, $user, 'courseOffering.academicSession', $request);

        return response()->json(['data' => $query->get()->map(fn(MoodleSyncCourse $c) => $this->serialize($c))->values()->all()]);
    }

    public function show(Request $request, MoodleSyncCourse $course): JsonResponse
    {
        $this->requireAdmin($request);
        $course->loadMissing('courseOffering.course');

        return response()->json(['data' => $this->serialize($course)]);
    }

    public function push(Request $request, int $courseOfferingId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushCourse($courseOfferingId, $admin);

        return response()->json($this->serialize($mapping), Response::HTTP_CREATED);
    }

    public function pushBulk(PushBulkCoursesRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $result = $this->sync->pushBulkCourses($request->validated('offeringIds'), $admin);

        return response()->json(['data' => [
            'pushed' => collect($result['pushed'])->map(fn(MoodleSyncCourse $c) => $this->serialize($c))->values()->all(),
            'errors' => $result['errors'],
        ]], Response::HTTP_CREATED);
    }

    public function pull(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCourses($admin)], Response::HTTP_CREATED);
    }

    public function pullOne(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCourse($moodleCourseId, $admin)], Response::HTTP_CREATED);
    }

    /**
     * GET /moodle-sync/courses/:moodleCourseId/diagnose-creation — Admin.
     * Added 2026-09-17: answers "who/when created this course, on Moodle's
     * own side" from Moodle's own timecreated column and its built-in
     * audit log, not from anything this app itself recorded.
     */
    public function diagnoseCreation(Request $request, int $moodleCourseId): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->diagnoseCourseCreation($moodleCourseId)]);
    }

    /** GET /moodle-sync/courses/my — Student. MISSING_BACKEND_APIS.md §2.15. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json(['data' => $this->sync->getMyCourses($user)]);
    }

    /**
     * DELETE /moodle-sync/courses/:id — Moodle Sync Reconcile & Reset
     * API_CONTRACTS.md §1 "for parity" with the existing category dismiss
     * endpoint. Deletes the MAPPING row only — never the CourseOffering.
     * Only allowed once reconcile has flagged the row REMOVED_IN_MOODLE;
     * otherwise 409 (dismissing an actively-synced mapping isn't what this
     * endpoint is for — reconcile it first).
     */
    public function destroy(Request $request, MoodleSyncCourse $course): JsonResponse
    {
        $this->requireAdmin($request);
        abort_if($course->sync_status !== 'REMOVED_IN_MOODLE', Response::HTTP_CONFLICT, 'MAPPING_STILL_ACTIVE');

        $course->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(MoodleSyncCourse $c): array
    {
        $course = $c->relationLoaded('courseOffering') ? $c->courseOffering?->course : null;

        return [
            'id' => $c->id,
            'courseOfferingId' => $c->course_offering_id,
            'courseCode' => $course?->code,
            'courseTitle' => $course?->title,
            'moodleCourseId' => $c->moodle_course_id,
            'moodleCategoryId' => $c->moodle_category_id,
            'moodleShortName' => $c->moodle_short_name,
            'moodleFullName' => $c->moodle_full_name,
            'syncStatus' => $c->sync_status,
            'syncDirection' => $c->sync_direction,
            'lastSyncAt' => optional($c->last_sync_at)?->toISOString(),
            'syncError' => $c->sync_error,
        ];
    }

    /** GET /moodle-sync/courses/lms-check — every portal course against the LMS courses (the LMS is the source of truth). */
    public function lmsCheck(Request $request, \App\Modules\MoodleSync\Support\CourseSync $check): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $check->report()]);
    }

    /** POST /moodle-sync/courses/lms-check/fix — preview (apply=false) or apply the chosen fixes. */
    public function lmsCheckFix(Request $request, \App\Modules\MoodleSync\Support\CourseSync $check): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            'fixes' => ['required', 'array', 'min:1', 'max:1000'],
            'fixes.*.courseId' => ['nullable', 'integer', 'required_unless:fixes.*.action,PULL'],
            'fixes.*.moodleCourseId' => ['nullable', 'integer', 'required_if:fixes.*.action,PULL'],
            'fixes.*.action' => ['required', 'in:LINK,MERGE_INTO,SYNC_DETAILS,DEACTIVATE,DELETE,PULL'],
        ]);

        return response()->json(['data' => $check->apply($data['fixes'], (bool) $data['apply'], $admin)]);
    }
}
