<?php

namespace App\Modules\Course\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Curriculum offerings (2026-11-25). Courses belong to a level and a
 * curriculum semester (courses.level_id, courses.curriculum_semester: 1 =
 * First, 2 = Second) and stay the same from session to session. Nobody
 * should have to add each session's offerings by hand: this makes them from
 * the curriculum, one per course per session, in the semester that matches
 * the course's curriculum semester (the Nth semester of the session by start
 * date), for the programs the course is mapped to.
 *
 * An offering is still one session's run of a course: its registrations,
 * results, attendance and timetable stay with that session. Each new
 * session's offering reuses the course's Moodle course
 * (MoodleSyncCourse::reuseFor()), so tutors keep one Moodle course.
 *
 * Runs automatically when a semester is created, when a course is placed in
 * the curriculum or mapped to a program, and daily (courses:generate-offerings);
 * an admin can also run it from the Offerings screen. Safe to run again:
 * an existing offering is never changed or duplicated.
 */
class CurriculumOfferingService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Every session that hasn't ended.
     *
     * @return array{sessions: int, created: int, linkedToMoodle: int, notPlaced: int}
     */
    public function generateUpcoming(?User $actor = null, ?array $majorProgramIds = null): array
    {
        $totals = ['sessions' => 0, 'created' => 0, 'linkedToMoodle' => 0, 'notPlaced' => $this->notPlacedCount()];
        $sessions = AcademicSession::query()->where('end_date', '>=', now()->startOfDay())
            ->when($majorProgramIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('major_program_id', $majorProgramIds ?: [0])->orWhereNull('major_program_id')))
            ->orderBy('start_date')->get();
        foreach ($sessions as $session) {
            $r = $this->generateForSession($session, null, false);
            $totals['sessions']++;
            $totals['created'] += $r['created'];
            $totals['linkedToMoodle'] += $r['linkedToMoodle'];
        }
        $this->log($actor, 'upcoming sessions', $totals);

        return $totals;
    }

    /**
     * One session (every semester of it).
     *
     * @return array{created: int, linkedToMoodle: int, notPlaced: int, semesters: list<array{id: int, name: string, term: int, created: int}>}
     */
    public function generateForSession(AcademicSession $session, ?User $actor = null, bool $audit = true): array
    {
        $out = ['created' => 0, 'linkedToMoodle' => 0, 'notPlaced' => $this->notPlacedCount(), 'semesters' => []];
        foreach ($this->semestersInOrder($session) as $i => $semester) {
            $r = $this->generateForSemester($semester, $i + 1, $session);
            $out['created'] += $r['created'];
            $out['linkedToMoodle'] += $r['linkedToMoodle'];
            $out['semesters'][] = ['id' => $semester->id, 'name' => $semester->name, 'term' => $i + 1, 'created' => $r['created']];
        }
        if ($audit) {
            $this->log($actor, "session {$session->name}", $out);
        }

        return $out;
    }

    /**
     * A course's offerings in sessions that haven't ended, oldest first.
     *
     * @return \Illuminate\Support\Collection<int, CourseOffering>
     */
    public static function liveOfferingsOf(int $courseId)
    {
        return CourseOffering::query()->where('course_id', $courseId)
            ->whereHas('academicSession', fn ($q) => $q->where('end_date', '>=', now()->startOfDay()))
            ->orderBy('academic_session_id')->orderBy('semester_id')->get();
    }

    /** A semester that was just created: its session's courses for its term. */
    public function generateForNewSemester(Semester $semester): void
    {
        $this->quietly(function () use ($semester) {
            $session = AcademicSession::query()->find($semester->academic_session_id);
            if ($session === null) {
                return;
            }
            // A new semester can shift the order (an earlier-dated one added later), so do the whole session.
            $this->generateForSession($session, null, false);
        });
    }

    /** A course placed in the curriculum or mapped to a program: its offerings in every session that hasn't ended. */
    public function generateForCourse(Course $course): void
    {
        $this->quietly(function () use ($course) {
            $course->refresh();
            $term = (int) $course->curriculum_semester;
            if ($term < 1 || ! $course->is_active) {
                return;
            }
            $majorProgramIds = DB::table('program_courses as pc')->join('programs as p', 'p.id', '=', 'pc.program_id')
                ->where('pc.course_id', $course->id)->pluck('p.major_program_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($majorProgramIds === [] && ! DB::table('program_courses')->where('course_id', $course->id)->exists()) {
                return; // not mapped to any program yet
            }
            $sessions = AcademicSession::query()->where('end_date', '>=', now()->startOfDay())
                ->where(fn ($w) => $w->whereIn('major_program_id', $majorProgramIds ?: [0])->orWhereNull('major_program_id'))->get();
            foreach ($sessions as $session) {
                $semester = $this->semestersInOrder($session)->get($term - 1);
                if ($semester !== null) {
                    $this->offer($course->id, $semester);
                }
            }
        });
    }

    /** @return array{created: int, linkedToMoodle: int} */
    private function generateForSemester(Semester $semester, int $term, AcademicSession $session): array
    {
        $created = $linked = 0;
        $courseIds = Course::query()->where('is_active', true)->where('curriculum_semester', $term)
            ->whereHas('programCourses', function ($q) use ($session) {
                if ($session->major_program_id !== null) {
                    $q->whereHas('program', fn ($p) => $p->where('major_program_id', $session->major_program_id));
                }
            })
            ->pluck('id');

        foreach ($courseIds as $courseId) {
            [$isNew, $isLinked] = $this->offer((int) $courseId, $semester);
            $created += (int) $isNew;
            $linked += (int) $isLinked;
        }

        return ['created' => $created, 'linkedToMoodle' => $linked];
    }

    /** @return array{0: bool, 1: bool} [offering created, newly linked to the course's Moodle course] */
    private function offer(int $courseId, Semester $semester): array
    {
        $offering = CourseOffering::query()->where('course_id', $courseId)->where('semester_id', $semester->id)->first();
        $isNew = false;
        if ($offering === null) {
            $offering = CourseOffering::query()->create([
                'course_id' => $courseId,
                'academic_session_id' => $semester->academic_session_id,
                'semester_id' => $semester->id,
                'status' => 'OPEN',
            ]);
            $isNew = true;
            // Its course's lecturers teach it too (2026-11-27).
            app(CourseLecturerService::class)->applyToOffering($offering);
        }

        $hadLink = MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->whereNotNull('moodle_course_id')->exists();
        $isLinked = ! $hadLink && MoodleSyncCourse::reuseFor($offering)?->moodle_course_id !== null;

        return [$isNew, $isLinked];
    }

    /** @return \Illuminate\Support\Collection<int, Semester> the session's semesters, term 1 first */
    private function semestersInOrder(AcademicSession $session)
    {
        return Semester::query()->where('academic_session_id', $session->id)->orderBy('start_date')->orderBy('id')->get()->values();
    }

    /** Active courses mapped to a program but with no curriculum semester: they can't be placed. */
    public function notPlacedCount(): int
    {
        return Course::query()->where('is_active', true)->whereNull('curriculum_semester')->whereHas('programCourses')->count();
    }

    private function log(?User $actor, string $scope, array $stats): void
    {
        if ($actor === null || ($stats['created'] ?? 0) + ($stats['linkedToMoodle'] ?? 0) === 0) {
            return;
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'CourseOffering', 'entityId' => 0,
            'newValues' => ['source' => 'curriculum', 'scope' => $scope] + array_intersect_key($stats, array_flip(['sessions', 'created', 'linkedToMoodle']))]);
    }

    /** Automatic runs must never break the save that triggered them. */
    private function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning('Curriculum offerings: automatic generation failed', ['error' => $e->getMessage()]);
        }
    }
}
