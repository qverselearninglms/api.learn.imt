<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\Cohort;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Program Structure Depth — sandbox/program-structure-depth/README.md §4.B,
 * API_CONTRACTS.md §2. Certificate's replacement for Session/Semester/
 * Level: seasonal intake batches around professional-body exam sittings,
 * independent of the institution's single active AcademicSession — more
 * than one Cohort (same or different Certificate programs) can be
 * OPEN/IN_PROGRESS at once, unlike AcademicSession's own partial-unique
 * "only one active at a time" constraint.
 */
class CohortService
{
    /** OPEN -> IN_PROGRESS -> EXAM_WINDOW -> CLOSED -> CERTIFIED, plus OPEN|IN_PROGRESS -> CANCELLED from either. README.md §4.B / API_CONTRACTS.md §2. */
    private const VALID_TRANSITIONS = [
        'OPEN' => ['IN_PROGRESS', 'CANCELLED'],
        'IN_PROGRESS' => ['EXAM_WINDOW', 'CANCELLED'],
        'EXAM_WINDOW' => ['CLOSED'],
        'CLOSED' => ['CERTIFIED'],
        'CERTIFIED' => [],
        'CANCELLED' => [],
    ];

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return Collection<int, Cohort> */
    public function list(array $filters): Collection
    {
        $query = Cohort::query()->withCount('students as enrolled_count')->with('program');

        if (! empty($filters['programId'])) {
            $query->where('program_id', $filters['programId']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('start_date')->get();
    }

    public function create(array $payload, User $admin): Cohort
    {
        $cohort = Cohort::query()->create([
            'program_id' => $payload['programId'],
            'code' => $payload['code'],
            'name' => $payload['name'],
            'start_date' => $payload['startDate'],
            'end_date' => $payload['endDate'],
            'exam_window_start' => $payload['examWindowStart'] ?? null,
            'exam_window_end' => $payload['examWindowEnd'] ?? null,
            'capacity' => $payload['capacity'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Cohort', 'entityId' => $cohort->id, 'newValues' => $payload]);

        return $cohort->fresh('program');
    }

    public function update(Cohort $cohort, array $payload, User $admin): Cohort
    {
        $old = $cohort->only(['name', 'start_date', 'end_date', 'exam_window_start', 'exam_window_end', 'capacity']);

        $updates = [];
        foreach ([
            'name' => 'name', 'startDate' => 'start_date', 'endDate' => 'end_date',
            'examWindowStart' => 'exam_window_start', 'examWindowEnd' => 'exam_window_end', 'capacity' => 'capacity',
        ] as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        $cohort->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Cohort', 'entityId' => $cohort->id, 'oldValues' => $old, 'newValues' => $payload]);

        return $cohort->fresh('program');
    }

    public function transition(Cohort $cohort, string $newStatus, ?string $reason, User $admin): Cohort
    {
        $allowed = self::VALID_TRANSITIONS[$cohort->status] ?? [];

        abort_unless(
            in_array($newStatus, $allowed, true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "INVALID_COHORT_TRANSITION: Cannot move cohort {$cohort->id} from {$cohort->status} to {$newStatus}."
        );

        $old = $cohort->status;
        $cohort->update(['status' => $newStatus]);

        $this->audit->log([
            'userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Cohort', 'entityId' => $cohort->id,
            'oldValues' => ['status' => $old], 'newValues' => ['status' => $newStatus, 'reason' => $reason],
        ]);

        return $cohort->fresh('program');
    }

    /** API_CONTRACTS.md §2 — only permitted while status=OPEN and enrolledCount=0, same immutable-once-referenced convention as Level elsewhere in this codebase. */
    public function delete(Cohort $cohort, User $admin): void
    {
        $enrolledCount = $cohort->students()->count();

        abort_if(
            $cohort->status !== 'OPEN' || $enrolledCount > 0,
            Response::HTTP_CONFLICT,
            "COHORT_HAS_ENROLLMENTS: Cannot delete cohort {$cohort->id} (status={$cohort->status}, enrolledCount={$enrolledCount}) — only an OPEN cohort with no enrolled students can be deleted."
        );

        $old = $cohort->only(['program_id', 'code', 'name']);
        $cohortId = $cohort->id;
        $cohort->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Cohort', 'entityId' => $cohortId, 'oldValues' => $old]);
    }
}
