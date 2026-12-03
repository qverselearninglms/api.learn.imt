<?php

namespace App\Modules\Course\Services;

use App\Models\Course\Course;
use App\Models\Course\CourseLecturer;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Lecturers are assigned to courses (2026-11-27). A course is level and
 * semester based and stays the same from session to session, and so does
 * who teaches it: a course lecturer teaches every offering of the course in
 * a session that hasn't ended ("live" offerings), including offerings made
 * for later sessions, until an admin removes them. Offerings in ended
 * sessions keep the lecturers who actually taught them, so past results,
 * evaluations and timetables still name the right person.
 *
 * Each offering still has its own course_offering_lecturers rows: grading,
 * results, timetables and the tutor's "Open in LMS" read those, unchanged.
 * A course's offerings share one Moodle course, so the lecturer is enrolled
 * there once and stays.
 */
class CourseLecturerService
{
    public const ROLES = ['primary', 'assistant', 'tutorial'];

    public function __construct(private readonly AuditService $audit) {}

    /** Offerings in sessions that haven't ended. */
    public static function live(Builder $offerings): Builder
    {
        return $offerings->whereHas('academicSession', fn ($q) => $q->where('end_date', '>=', now()->startOfDay()));
    }

    public function assign(Course $course, int $lecturerId, string $role, User $actor): CourseLecturer
    {
        abort_if(
            CourseLecturer::query()->where('course_id', $course->id)->where('lecturer_id', $lecturerId)->exists(),
            Response::HTTP_CONFLICT,
            'This lecturer is already assigned to this course.'
        );

        [$assignment, $rowIds] = DB::transaction(function () use ($course, $lecturerId, $role, $actor) {
            $assignment = CourseLecturer::query()->create([
                'course_id' => $course->id, 'lecturer_id' => $lecturerId, 'role' => $role, 'assigned_by' => $actor->id,
            ]);
            $rowIds = $this->applyToLiveOfferings($assignment);
            $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'CourseLecturer', 'entityId' => $assignment->id,
                'newValues' => ['courseId' => $course->id, 'lecturerId' => $lecturerId, 'role' => $role, 'offeringsUpdated' => count($rowIds)]]);

            return [$assignment, $rowIds];
        });

        $this->pushLater($rowIds, $actor);

        return $assignment;
    }

    public function changeRole(CourseLecturer $assignment, string $role, User $actor): CourseLecturer
    {
        $old = $assignment->role;
        $rowIds = DB::transaction(function () use ($assignment, $role, $old, $actor) {
            $assignment->update(['role' => $role]);
            $rowIds = $this->applyToLiveOfferings($assignment);
            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'CourseLecturer', 'entityId' => $assignment->id,
                'oldValues' => ['role' => $old], 'newValues' => ['role' => $role]]);

            return $rowIds;
        });
        $this->pushLater($rowIds, $actor);

        return $assignment;
    }

    /** Takes the lecturer off the course's live offerings too; ended sessions keep them. */
    public function remove(CourseLecturer $assignment, User $actor): void
    {
        $rows = CourseOfferingLecturer::query()->where('lecturer_id', $assignment->lecturer_id)
            ->whereIn('offering_id', self::live(CourseOffering::query()->where('course_id', $assignment->course_id))->select('id'))
            ->get();

        // Read before deleting: the Moodle mappings cascade away with the rows.
        $moodleUserId = MoodleSyncUser::query()->where('user_id', $assignment->lecturer()->value('user_id'))->value('moodle_user_id');
        $moodleCourseIds = MoodleSyncCourse::query()->whereIn('course_offering_id', $rows->pluck('offering_id'))
            ->whereNotNull('moodle_course_id')->pluck('moodle_course_id')->unique()->values()->all();

        DB::transaction(function () use ($assignment, $rows, $actor) {
            CourseOfferingLecturer::query()->whereIn('id', $rows->pluck('id'))->delete();
            $assignment->delete();
            $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'CourseLecturer', 'entityId' => $assignment->id,
                'oldValues' => ['courseId' => $assignment->course_id, 'lecturerId' => $assignment->lecturer_id, 'role' => $assignment->role, 'offeringsUpdated' => $rows->count()]]);
        });

        if ($moodleUserId !== null && $moodleCourseIds !== []) {
            $actorId = $actor->id;
            dispatch(static function () use ($moodleUserId, $moodleCourseIds, $actorId) {
                $syncActor = User::query()->find($actorId);
                foreach ($moodleCourseIds as $moodleCourseId) {
                    try {
                        app(MoodleSyncService::class)->unenrolLecturerFromCourse((int) $moodleUserId, (int) $moodleCourseId, $syncActor);
                    } catch (Throwable $e) {
                        Log::warning('Moodle unenrol after course unassignment failed', ['moodleUserId' => $moodleUserId, 'moodleCourseId' => $moodleCourseId, 'error' => $e->getMessage()]);
                    }
                }
            })->afterResponse();
        }
    }

    /**
     * A new offering takes its course's lecturers (if its session hasn't ended).
     *
     * @return int number of lecturers added
     */
    public function applyToOffering(CourseOffering $offering): int
    {
        if (! self::live(CourseOffering::query()->whereKey($offering->id))->exists()) {
            return 0;
        }
        $added = 0;
        foreach (CourseLecturer::query()->where('course_id', $offering->course_id)->get() as $a) {
            $added += DB::table('course_offering_lecturers')->insertOrIgnore([
                'offering_id' => $offering->id, 'lecturer_id' => $a->lecturer_id, 'role' => $a->role, 'created_at' => now(),
            ]);
        }

        return $added;
    }

    /**
     * Daily (courses:generate-offerings): every live offering has its course's
     * lecturers, and each of those rows on an offering linked to a Moodle
     * course is recorded there. Offerings with no Moodle course are left
     * alone: pushing them would make a new Moodle course.
     *
     * @return array{added: int, pushed: int, failed: int}
     */
    public function applyAll(User $actor): array
    {
        $added = 0;
        foreach (CourseLecturer::query()->orderBy('id')->get() as $a) {
            $added += count($this->applyToLiveOfferings($a, onlyNew: true));
        }

        // Course lecturers' rows on live offerings linked to a Moodle course, not yet recorded there.
        $pending = DB::table('course_offering_lecturers as ol')
            ->join('course_offerings as o', 'o.id', '=', 'ol.offering_id')
            ->join('academic_sessions as s', 's.id', '=', 'o.academic_session_id')
            ->join('moodle_sync_courses as mc', 'mc.course_offering_id', '=', 'o.id')
            ->join('course_lecturers as cl', fn ($j) => $j->on('cl.course_id', '=', 'o.course_id')->on('cl.lecturer_id', '=', 'ol.lecturer_id'))
            ->where('s.end_date', '>=', now()->startOfDay())
            ->whereNotNull('mc.moodle_course_id')
            ->whereNotExists(fn ($q) => $q->from('moodle_sync_lecturer_assignments as m')
                ->whereColumn('m.offering_lecturer_id', 'ol.id')->where('m.sync_status', 'SYNCED'))
            ->pluck('ol.id');

        $pushed = $failed = 0;
        foreach ($pending as $id) {
            try {
                $status = app(MoodleSyncService::class)->pushLecturerAssignment((int) $id, $actor)->sync_status;
                $status === 'SYNCED' ? $pushed++ : $failed++;
            } catch (Throwable $e) {
                $failed++;
                Log::warning('Course lecturer Moodle push failed', ['offeringLecturerId' => $id, 'error' => $e->getMessage()]);
            }
        }

        return ['added' => $added, 'pushed' => $pushed, 'failed' => $failed];
    }

    /**
     * Puts the assignment on every live offering of its course (role kept in
     * step). Returns the ids of rows added or changed.
     *
     * @return list<int>
     */
    private function applyToLiveOfferings(CourseLecturer $a, bool $onlyNew = false): array
    {
        $ids = [];
        $offerings = self::live(CourseOffering::query()->where('course_id', $a->course_id))->pluck('id');
        foreach ($offerings as $offeringId) {
            $row = CourseOfferingLecturer::query()->where('offering_id', $offeringId)->where('lecturer_id', $a->lecturer_id)->first();
            if ($row === null) {
                $row = CourseOfferingLecturer::query()->create(['offering_id' => $offeringId, 'lecturer_id' => $a->lecturer_id, 'role' => $a->role, 'created_at' => now()]);
                $ids[] = $row->id;
            } elseif (! $onlyNew && $row->role !== $a->role) {
                $row->update(['role' => $a->role]);
                $ids[] = $row->id;
            }
        }

        return $ids;
    }

    /** Enrols the lecturer in Moodle after the response, only on offerings linked to a Moodle course. */
    private function pushLater(array $rowIds, User $actor): void
    {
        if ($rowIds === []) {
            return;
        }
        $linked = CourseOfferingLecturer::query()->whereIn('id', $rowIds)
            ->whereIn('offering_id', MoodleSyncCourse::query()->whereNotNull('moodle_course_id')->select('course_offering_id'))
            ->pluck('id')->all();
        if ($linked === []) {
            return;
        }
        $actorId = $actor->id;
        dispatch(static function () use ($linked, $actorId) {
            $syncActor = User::query()->find($actorId);
            if ($syncActor === null) {
                return;
            }
            foreach ($linked as $id) {
                try {
                    app(MoodleSyncService::class)->pushLecturerAssignment((int) $id, $syncActor);
                } catch (Throwable $e) {
                    Log::warning('Course lecturer Moodle push failed', ['offeringLecturerId' => $id, 'error' => $e->getMessage()]);
                }
            }
        })->afterResponse();
    }

    /** @return Collection<int, CourseLecturer> */
    public function forLecturer(int $lecturerId): Collection
    {
        return CourseLecturer::query()->where('lecturer_id', $lecturerId)
            ->with(['course.level', 'course.programCourses.program'])->get()
            ->sortBy(fn ($a) => $a->course?->code)->values();
    }
}
