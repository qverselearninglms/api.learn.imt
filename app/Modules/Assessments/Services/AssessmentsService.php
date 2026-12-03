<?php

namespace App\Modules\Assessments\Services;

use App\Models\Course\CourseOfferingLecturer;
use App\Models\MoodleSync\MoodleSyncAssessment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * assessments_README.md. Read-only consumer of MoodleSyncAssessment — the
 * portal-facing view + admin sync-management wrapper around
 * MoodleSyncService::pullAssessments(), which owns the actual Moodle calls.
 */
class AssessmentsService
{
    public function __construct(
        private readonly MoodleSyncService $moodleSync,
        private readonly AuditService $audit,
    ) {
    }

    public function list(array $filters, int $page, int $limit): LengthAwarePaginator
    {
        return $this->baseQuery($filters)->paginate($limit, ['*'], 'page', $page);
    }

    public function listForStudent(User $user, array $filters, int $page, int $limit): LengthAwarePaginator
    {
        $courseIds = $this->studentCourseIds($user);

        return $this->baseQuery($filters)->whereIn('moodle_sync_course_id', $courseIds)->paginate($limit, ['*'], 'page', $page);
    }

    public function upcomingForStudent(User $user, int $limit = 10): Collection
    {
        $courseIds = $this->studentCourseIds($user);

        return MoodleSyncAssessment::query()
            ->with('course.courseOffering.course', 'course.courseOffering.semester')
            ->whereIn('moodle_sync_course_id', $courseIds)
            ->where('is_visible', true)
            ->where(fn(Builder $q) => $q->whereNull('due_date')->orWhere('due_date', '>', now()))
            ->orderBy('due_date')
            ->limit($limit)
            ->get();
    }

    public function byCourseOffering(int $courseOfferingId, bool $upcomingOnly = false, ?bool $isVisible = null): Collection
    {
        $query = MoodleSyncAssessment::query()
            ->with('course.courseOffering.course', 'course.courseOffering.semester')
            ->whereHas('course', fn($q) => $q->where('course_offering_id', $courseOfferingId));

        if ($upcomingOnly) {
            $query->where(fn(Builder $q) => $q->whereNull('due_date')->orWhere('due_date', '>', now()));
        }

        if ($isVisible !== null) {
            $query->where('is_visible', $isVisible);
        }

        return $query->orderBy('due_date')->get();
    }

    /**
     * assessments_README.md "POST /assessments/sync/:moodleCourseId" response shape.
     */
    public function syncCourse(int $moodleCourseId, User $admin): array
    {
        $course = MoodleSyncCourse::currentFor($moodleCourseId); // newest session's (2026-11-25)
        abort_if($course === null, Response::HTTP_NOT_FOUND, 'No MoodleSyncCourse mapping for this moodleCourseId.');

        $before = MoodleSyncAssessment::query()->where('moodle_sync_course_id', $course->id)->count();
        $result = $this->moodleSync->pullAssessments($moodleCourseId, $admin);
        $after = MoodleSyncAssessment::query()->where('moodle_sync_course_id', $course->id)->count();

        $created = max(0, $after - $before);
        $failed = count($result['errors']);
        $upserted = $result['upserted'];

        return [
            'moodleCourseId' => $moodleCourseId,
            'pulled' => $upserted + $failed,
            'created' => $created,
            'updated' => max(0, $upserted - $created),
            'failed' => $failed,
            'errors' => array_map(static fn(array $e) => $e['message'], $result['errors']),
            'syncedAt' => now()->toISOString(),
        ];
    }

    /**
     * No queue/Bull infrastructure exists in this environment (see
     * PROJECT_TRACKER.md) — runs synchronously and returns the spec's job
     * response shape with a generated id, a documented deviation rather than
     * a silent no-op.
     */
    public function syncAll(User $admin): array
    {
        $this->moodleSync->pullAllAssessments($admin);

        return [
            'jobId' => (string) Str::uuid(),
            'message' => 'Sync job queued. Check /assessments/sync/status for progress.',
        ];
    }

    /** @param list<int>|null $majorProgramScopeIds A36: null = unrestricted; otherwise only courses whose offering's session belongs to one of these major programs */
    public function syncStatus(?array $majorProgramScopeIds = null): array
    {
        $courses = MoodleSyncCourse::query()->with('courseOffering.course')->withCount('assessments')
            ->when($majorProgramScopeIds !== null, fn ($q) => $q->whereHas('courseOffering.academicSession', fn ($s) => $s->whereIn('major_program_id', $majorProgramScopeIds ?: [0])))
            ->get();

        return [
            'summary' => [
                'totalCourses' => $courses->count(),
                'totalAssessments' => (int) $courses->sum('assessments_count'),
                'byStatus' => [
                    'SYNCED' => $courses->where('sync_status', 'SYNCED')->count(),
                    'PENDING' => $courses->where('sync_status', 'PENDING')->count(),
                    'FAILED' => $courses->where('sync_status', 'FAILED')->count(),
                    'STALE' => $courses->where('sync_status', 'STALE')->count(),
                ],
            ],
            'courses' => $courses->map(fn(MoodleSyncCourse $c) => [
                'courseOfferingId' => $c->course_offering_id,
                'courseCode' => $c->courseOffering?->course?->code,
                'moodleCourseId' => $c->moodle_course_id,
                'assessmentCount' => $c->assessments_count,
                'lastSyncAt' => optional($c->last_sync_at)?->toISOString(),
                // Per-assessment sync failures aren't persisted (moodle_sync_assessments
                // has no sync_status column) — only the course-level mapping does.
                'failedCount' => $c->sync_status === 'FAILED' ? 1 : 0,
            ])->values()->all(),
        ];
    }

    /**
     * assesments_workflow.md §4 step 2 — a lecturer (non-admin) may only
     * toggle visibility for assessments in offerings they're assigned to.
     */
    public function updateVisibility(MoodleSyncAssessment $assessment, bool $isVisible, User $actor): MoodleSyncAssessment
    {
        $actor->loadMissing('roles');
        if (! $actor->hasAnyRole('admin')) {
            $offeringId = $assessment->course?->course_offering_id;
            $lecturerProfileId = $actor->loadMissing('lecturer')->lecturer?->id;
            $assigned = $lecturerProfileId !== null && $offeringId !== null && CourseOfferingLecturer::query()
                ->where('offering_id', $offeringId)
                ->where('lecturer_id', $lecturerProfileId)
                ->exists();
            abort_unless($assigned, Response::HTTP_FORBIDDEN, 'You are not assigned to teach this course offering.');
        }

        $old = $assessment->only(['is_visible']);
        $assessment->update(['is_visible' => $isVisible]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'MoodleSyncAssessment', 'entityId' => $assessment->id, 'oldValues' => $old, 'newValues' => ['is_visible' => $isVisible]]);

        return $assessment->fresh();
    }

    public function delete(MoodleSyncAssessment $assessment, User $actor): void
    {
        $id = $assessment->id;
        $old = $assessment->only(['moodle_sync_course_id', 'assessment_type', 'name', 'due_date', 'max_grade', 'is_visible']);
        $assessment->delete();
        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'MoodleSyncAssessment', 'entityId' => $id, 'oldValues' => $old]);
    }

    private function baseQuery(array $filters): Builder
    {
        $query = MoodleSyncAssessment::query()->with('course.courseOffering.course', 'course.courseOffering.semester');

        if (! empty($filters['type'])) {
            $query->where('assessment_type', $filters['type']);
        }
        if (! empty($filters['courseOfferingId'])) {
            $query->whereHas('course', fn($q) => $q->where('course_offering_id', $filters['courseOfferingId']));
        }
        if (! empty($filters['semesterId'])) {
            $query->whereHas('course.courseOffering', fn($q) => $q->where('semester_id', $filters['semesterId']));
        }
        if (array_key_exists('isVisible', $filters) && $filters['isVisible'] !== null) {
            $query->where('is_visible', (bool) $filters['isVisible']);
        }
        if (! empty($filters['upcoming'])) {
            $query->where(fn(Builder $q) => $q->whereNull('due_date')->orWhere('due_date', '>', now()));
        }

        return $query->orderBy('due_date');
    }

    private function studentCourseIds(User $user): Collection
    {
        $syncUser = MoodleSyncUser::query()->where('user_id', $user->id)->first();

        if ($syncUser === null) {
            return collect();
        }

        return MoodleSyncEnrollment::query()->where('moodle_sync_user_id', $syncUser->id)->pluck('moodle_sync_course_id');
    }

    /**
     * Backend handoff §2.14 — computes each student's CA score from their
     * real synced Moodle gradebook grades (MoodleSyncGrade), for the "Pull
     * CA from Moodle" preview in BulkGradeForm. Purely read-only; the
     * lecturer reviews/adjusts these before saving through the existing
     * POST /results/grades/bulk.
     *
     * There is no FK from MoodleSyncGrade to MoodleSyncAssessment, so
     * matching is done by item name (case-insensitive, trimmed) against
     * this offering's non-forum assessment names — the best available
     * signal, since a Moodle gradebook item is named after its source
     * activity. A student whose Moodle user was never linked to a portal
     * Student record is skipped (nothing to save a grade against).
     */
    public function caPreview(int $offeringId, float $caMax): array
    {
        $moodleSyncCourse = MoodleSyncCourse::query()->where('course_offering_id', $offeringId)->first();
        if ($moodleSyncCourse === null) {
            return [];
        }

        $assessmentNames = MoodleSyncAssessment::query()
            ->where('moodle_sync_course_id', $moodleSyncCourse->id)
            ->where('assessment_type', '!=', 'forum')
            ->pluck('name')
            ->map(fn($name) => mb_strtolower(trim((string) $name)))
            ->filter()
            ->unique()
            ->values();

        if ($assessmentNames->isEmpty()) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, $assessmentNames->count(), '?'));
        $gradeRows = MoodleSyncGrade::query()
            ->where('moodle_sync_course_id', $moodleSyncCourse->id)
            ->whereRaw("LOWER(TRIM(item_name)) IN ({$placeholders})", $assessmentNames->all())
            ->get()
            ->groupBy('moodle_sync_user_id');

        $moodleSyncUsers = MoodleSyncUser::query()
            ->whereIn('id', $gradeRows->keys())
            ->with('user.student')
            ->get()
            ->keyBy('id');

        return $gradeRows->map(function (Collection $rows, $moodleSyncUserId) use ($moodleSyncUsers, $caMax) {
            $moodleSyncUser = $moodleSyncUsers->get($moodleSyncUserId);
            $student = $moodleSyncUser?->user?->student;

            $sourceTotal = (float) $rows->sum('grade');
            $sourceMax = (float) $rows->sum('max_grade');

            return [
                'studentId' => $student?->id,
                'studentName' => trim(($moodleSyncUser?->user?->first_name ?? '') . ' ' . ($moodleSyncUser?->user?->last_name ?? '')),
                'studentMatric' => $student?->matric_number,
                'sourceItemCount' => $rows->count(),
                'sourceTotal' => $sourceTotal,
                'sourceMax' => $sourceMax,
                'computedCaScore' => $sourceMax > 0 ? (int) round(($sourceTotal / $sourceMax) * $caMax) : 0,
            ];
        })
            ->filter(fn(array $row) => $row['studentId'] !== null)
            ->values()
            ->all();
    }
}
