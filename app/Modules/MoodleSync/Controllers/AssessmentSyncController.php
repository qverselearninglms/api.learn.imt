<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncAssessment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class AssessmentSyncController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesByMajorProgram;

    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    /**
     * GET /moodle-sync/assessments/sync-status — dashboard aggregate.
     * assesments_workflow.md notes MoodleSyncAssessment has no syncStatus
     * of its own — sync state lives on the course
     * (MoodleSyncCourse.sync_status) — so this is a course-level rollup,
     * plus the total assessment count and the most recent pull. Literal
     * route, registered before the numeric wildcards in this group.
     */
    public function syncStatus(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);   // A36
        $inScope = fn ($q) => $scopeIds === null ? $q : $q->whereHas('courseOffering.academicSession', fn ($s) => $s->whereIn('major_program_id', $scopeIds ?: [0]));

        $coursesByStatus = $inScope(MoodleSyncCourse::query())
            ->selectRaw('sync_status, count(*) as count')
            ->groupBy('sync_status')
            ->pluck('count', 'sync_status')
            ->all();

        return response()->json(['data' => [
            'totalAssessments' => MoodleSyncAssessment::query()->when($scopeIds !== null, fn ($q) => $q->whereHas('course.courseOffering.academicSession', fn ($s) => $s->whereIn('major_program_id', $scopeIds ?: [0])))->count(),
            'totalSyncedCourses' => $coursesByStatus['SYNCED'] ?? 0,
            'coursesByStatus' => [
                'PENDING' => $coursesByStatus['PENDING'] ?? 0,
                'SYNCED' => $coursesByStatus['SYNCED'] ?? 0,
                'FAILED' => $coursesByStatus['FAILED'] ?? 0,
                'STALE' => $coursesByStatus['STALE'] ?? 0,
            ],
            'lastSyncAt' => ($raw = MoodleSyncAssessment::query()->max('last_sync_at')) !== null ? Carbon::parse($raw)->toISOString() : null,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = MoodleSyncAssessment::query()->with('course.courseOffering.course');
        $offeringFilter = $request->filled('courseOfferingId') ? $request->integer('courseOfferingId') : ($request->filled('offeringId') ? $request->integer('offeringId') : null);
        if ($offeringFilter !== null) {
            $query->whereHas('course', fn($q) => $q->where('course_offering_id', $offeringFilter));
        }
        if ($request->filled('type')) {
            $query->where('assessment_type', $request->string('type'));
        }

        return response()->json(['data' => $query->orderBy('due_date')->get()->map(fn(MoodleSyncAssessment $a) => $this->serialize($a))->values()->all()]);
    }

    public function byCourse(Request $request, int $courseOfferingId): JsonResponse
    {
        $this->authenticatedUser($request);

        $assessments = MoodleSyncAssessment::query()
            ->with('course.courseOffering.course')
            ->whereHas('course', fn($q) => $q->where('course_offering_id', $courseOfferingId))
            ->orderBy('due_date')
            ->get();

        return response()->json(['data' => $assessments->map(fn(MoodleSyncAssessment $a) => $this->serialize($a))->values()->all()]);
    }

    public function upcoming(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('student'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');
        $assessments = $this->sync->getUpcomingAssessments($user);

        return response()->json(['data' => collect($assessments)->map(fn(MoodleSyncAssessment $a) => $this->serialize($a))->values()->all()]);
    }

    public function pull(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullAssessments($moodleCourseId, $admin)], Response::HTTP_CREATED);
    }

    public function pullAll(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullAllAssessments($admin)], Response::HTTP_CREATED);
    }

    private function serialize(MoodleSyncAssessment $a): array
    {
        return [
            'id' => $a->id,
            'assessmentType' => $a->assessment_type,
            'name' => $a->name,
            'description' => $a->description,
            'dueDate' => optional($a->due_date)?->toISOString(),
            'maxGrade' => $a->max_grade !== null ? (float) $a->max_grade : null,
            'course' => $a->relationLoaded('course') && $a->course !== null ? [
                'moodleShortName' => $a->course->moodle_short_name,
                'moodleFullName' => $a->course->moodle_full_name,
                'courseOffering' => $a->course->courseOffering !== null ? [
                    'course' => ['code' => $a->course->courseOffering->course->code, 'title' => $a->course->courseOffering->course->title],
                ] : null,
            ] : null,
        ];
    }
}
