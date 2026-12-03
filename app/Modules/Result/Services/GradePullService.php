<?php

namespace App\Modules\Result\Services;

use App\Models\Result\GradePullJob;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Jobs\PullOfferingGradesJob;

/** Creates the grade_pull_jobs parent and queues one PullOfferingGradesJob per in-scope, Moodle-linked offering. */
class GradePullService
{
    public function __construct(private readonly ResultScope $scope, private readonly AuditService $audit)
    {
    }

    /**
     * @param list<int>|null $offeringIds
     * @param User|null $actor null = the scheduler (no scope filter)
     */
    public function start(?User $actor, int $semesterId, ?int $majorProgramId = null, ?array $offeringIds = null): GradePullJob
    {
        // Backend brief item 2 (2026-09-28): a locked semester must reject
        // every result write, including a queued Moodle pull — pulling new
        // scores into a supposedly-frozen semester is exactly the kind of
        // write the lock exists to stop, even though the job itself runs
        // after the request returns.
        $semester = \App\Models\Academic\Semester::query()->find($semesterId);
        if ($semester?->isLocked()) {
            throw new \App\Modules\Result\Exceptions\ResultException('SEMESTER_LOCKED', 'This semester is locked; results cannot be pulled.', 423);
        }

        $query = $actor !== null
            ? $this->scope->offerings($actor, $majorProgramId)
            : \App\Models\Course\CourseOffering::query()->when($majorProgramId, fn ($q) => $q->whereHas('academicSession', fn ($s) => $s->where('major_program_id', $majorProgramId)));

        $offerings = $query->where('semester_id', $semesterId)
            ->whereHas('moodleSyncCourse', fn ($q) => $q->whereNotNull('moodle_course_id'))
            ->when($offeringIds, fn ($q) => $q->whereIn('id', $offeringIds))
            ->pluck('id');

        $job = GradePullJob::query()->create([
            'semester_id' => $semesterId,
            'major_program_id' => $majorProgramId,
            'requested_by' => $actor?->id,
            'status' => $offerings->isEmpty() ? 'COMPLETED' : 'QUEUED',
            'offerings_total' => $offerings->count(),
            'finished_at' => $offerings->isEmpty() ? now() : null,
        ]);

        foreach ($offerings as $offeringId) {
            config('queue.default') === 'sync'
                ? dispatch(new PullOfferingGradesJob($job->id, (int) $offeringId))->afterResponse()
                : dispatch(new PullOfferingGradesJob($job->id, (int) $offeringId));
        }

        $this->audit->log(['userId' => $actor?->id ?? 0, 'action' => 'SYNC', 'entityType' => 'GradePullJob', 'entityId' => $job->id, 'newValues' => ['semesterId' => $semesterId, 'majorProgramId' => $majorProgramId, 'offerings' => $offerings->count()]]);

        return $job;
    }
}
