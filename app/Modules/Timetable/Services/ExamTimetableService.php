<?php

namespace App\Modules\Timetable\Services;

use App\Models\Course\CourseOfferingLecturer;
use App\Models\Timetable\ExamSchedule;
use App\Models\Timetable\Venue;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exam Timetable — sandbox/exam-timetable/README.md/API_CONTRACTS.md. A
 * separate entity from ClassSchedule (see README.md §1): one-off dated
 * sittings, capacity-aware venues, invigilators instead of a lecturer.
 * No hard conflict prevention in this first pass (README.md §3) — a
 * genuine institution sometimes deliberately double-books, e.g. splitting
 * a large cohort across two simultaneous sittings in the same hall for
 * different courses — check-conflict() is advisory only, called by the
 * admin UI to warn before submit, never to block create/update.
 */
class ExamTimetableService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    // ------------------------------------------------------------------
    // Venues
    // ------------------------------------------------------------------

    public function listVenues(array $filters): Collection
    {
        $query = Venue::query();

        if (array_key_exists('isExamHall', $filters)) {
            $query->where('is_exam_hall', (bool) $filters['isExamHall']);
        }
        if (array_key_exists('isActive', $filters)) {
            $query->where('is_active', (bool) $filters['isActive']);
        }

        return $query->orderBy('name')->get();
    }

    public function createVenue(array $payload, User $admin): Venue
    {
        $venue = Venue::query()->create([
            'name' => $payload['name'],
            'capacity' => $payload['capacity'],
            'location' => $payload['location'] ?? null,
            'is_exam_hall' => $payload['isExamHall'] ?? true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Venue', 'entityId' => $venue->id, 'newValues' => $payload]);

        return $venue;
    }

    public function updateVenue(Venue $venue, array $payload, User $admin): Venue
    {
        $old = $venue->only(['name', 'capacity', 'location', 'is_exam_hall', 'is_active']);

        $updates = [];
        foreach ([
            'name' => 'name', 'capacity' => 'capacity', 'location' => 'location',
            'isExamHall' => 'is_exam_hall', 'isActive' => 'is_active',
        ] as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        $venue->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Venue', 'entityId' => $venue->id, 'oldValues' => $old, 'newValues' => $payload]);

        return $venue->fresh();
    }

    public function deleteVenue(Venue $venue, User $admin): void
    {
        abort_if(
            $venue->examSchedules()->exists(),
            Response::HTTP_CONFLICT,
            'VENUE_HAS_EXAM_SCHEDULES: Cannot delete a venue that still has exam schedules. Reassign or delete those first.'
        );

        $old = $venue->only(['name', 'capacity']);
        $venueId = $venue->id;
        $venue->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Venue', 'entityId' => $venueId, 'oldValues' => $old]);
    }

    // ------------------------------------------------------------------
    // Exam schedules
    // ------------------------------------------------------------------

    public function list(array $filters, int $page, int $limit): LengthAwarePaginator
    {
        $query = ExamSchedule::query()->with('courseOffering.course', 'venue');

        foreach (['venueId' => 'venue_id', 'courseOfferingId' => 'course_offering_id'] as $input => $column) {
            if (! empty($filters[$input])) {
                $query->where($column, $filters[$input]);
            }
        }
        if (! empty($filters['semesterId'])) {
            // API_CONTRACTS.md §2 — "filters via the linked
            // courseOffering.semesterId, same resolution pattern
            // ClassSchedule's own semester-scoped queries already use."
            $query->whereHas('courseOffering', fn($q) => $q->where('semester_id', $filters['semesterId']));
        }
        if (! empty($filters['from'])) {
            $query->where('exam_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('exam_date', '<=', $filters['to']);
        }

        // Major-Program Scoping, added 2026-09-22 — resolved in the
        // controller (ScopesByMajorProgram::resolveMajorProgramScopeIds(),
        // including the OUT_OF_SCOPE abort), same division of
        // responsibility as StudentCreationService/listStudents(): null
        // means unrestricted, [] means "this caller's scope is genuinely
        // empty — return nothing." Scoped through the exam's course
        // offering's course, via the same many-to-many program mapping
        // CourseOfferingController's own index() already scopes through.
        if (array_key_exists('majorProgramScopeIds', $filters) && $filters['majorProgramScopeIds'] !== null) {
            $ids = $filters['majorProgramScopeIds'];
            $query->whereHas('courseOffering.course.programCourses.program', fn($q) => $q->whereIn('major_program_id', $ids));
        }

        return $query->orderBy('exam_date')->orderBy('start_time')->paginate($limit, ['*'], 'page', $page);
    }

    /** Every exam this lecturer invigilates OR whose course they teach, upcoming first. */
    public function my(User $user): Collection
    {
        $lecturerId = $user->lecturer?->id;

        return ExamSchedule::query()
            ->with('courseOffering.course', 'venue')
            ->where(function ($q) use ($user, $lecturerId) {
                $q->whereJsonContains('invigilator_ids', $user->id);
                if ($lecturerId !== null) {
                    $offeringIds = CourseOfferingLecturer::query()->where('lecturer_id', $lecturerId)->pluck('offering_id');
                    $q->orWhereIn('course_offering_id', $offeringIds);
                }
            })
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->get();
    }

    public function create(array $payload, User $admin): ExamSchedule
    {
        $exam = ExamSchedule::query()->create([
            'course_offering_id' => $payload['courseOfferingId'],
            'venue_id' => $payload['venueId'],
            'exam_date' => $payload['examDate'],
            'start_time' => $payload['startTime'],
            'end_time' => $payload['endTime'],
            'exam_type' => $payload['examType'] ?? 'REGULAR',
            'invigilator_ids' => $payload['invigilatorIds'] ?? [],
            'notes' => $payload['notes'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'ExamSchedule', 'entityId' => $exam->id, 'newValues' => $payload]);

        return $exam->fresh(['courseOffering.course', 'venue']);
    }

    public function update(ExamSchedule $exam, array $payload, User $admin): ExamSchedule
    {
        $old = $exam->only(['venue_id', 'exam_date', 'start_time', 'end_time', 'exam_type', 'status', 'invigilator_ids', 'notes']);

        $updates = [];
        foreach ([
            'venueId' => 'venue_id', 'examDate' => 'exam_date', 'startTime' => 'start_time',
            'endTime' => 'end_time', 'examType' => 'exam_type', 'status' => 'status',
            'invigilatorIds' => 'invigilator_ids', 'notes' => 'notes',
        ] as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        $exam->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'ExamSchedule', 'entityId' => $exam->id, 'oldValues' => $old, 'newValues' => $payload]);

        return $exam->fresh(['courseOffering.course', 'venue']);
    }

    public function delete(ExamSchedule $exam, User $admin): void
    {
        $old = $exam->only(['course_offering_id', 'venue_id', 'exam_date']);
        $examId = $exam->id;
        $exam->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'ExamSchedule', 'entityId' => $examId, 'oldValues' => $old]);
    }

    /**
     * API_CONTRACTS.md §3 — advisory only (README.md §3): warns, never
     * blocks. venueConflict checks any OTHER exam in the same venue whose
     * [startTime,endTime) overlaps the requested window on the same date;
     * invigilatorConflicts checks the same overlap per requested
     * invigilator id across any exam that lists them.
     */
    public function checkConflict(int $venueId, string $examDate, string $startTime, string $endTime, array $invigilatorIds, ?int $excludeExamId = null): array
    {
        $overlapping = ExamSchedule::query()
            ->where('exam_date', $examDate)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->when($excludeExamId !== null, fn($q) => $q->where('id', '!=', $excludeExamId))
            ->with('courseOffering.course')
            ->get();

        $venueConflicts = $overlapping->where('venue_id', $venueId);

        $invigilatorConflicts = [];
        foreach ($invigilatorIds as $userId) {
            $conflicts = $overlapping->filter(fn(ExamSchedule $e) => in_array((int) $userId, $e->invigilator_ids ?? [], true));
            if ($conflicts->isNotEmpty()) {
                $invigilatorConflicts[] = [
                    'userId' => (int) $userId,
                    'conflictingExams' => $conflicts->map(fn(ExamSchedule $e) => ['id' => $e->id, 'courseCode' => $e->courseOffering?->course?->code])->values()->all(),
                ];
            }
        }

        return [
            'venueConflict' => [
                'hasConflict' => $venueConflicts->isNotEmpty(),
                'conflictingExams' => $venueConflicts->map(fn(ExamSchedule $e) => [
                    'id' => $e->id, 'courseCode' => $e->courseOffering?->course?->code,
                    'startTime' => $e->start_time, 'endTime' => $e->end_time,
                ])->values()->all(),
            ],
            'invigilatorConflicts' => $invigilatorConflicts,
        ];
    }
}
