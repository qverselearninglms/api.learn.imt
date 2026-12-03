<?php

namespace App\Modules\User\Services;

use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\LegacyMigration\Reconcile\MoodleEvidenceSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A student's academic history (2026-11-26), session by session: their level,
 * the courses they took each semester with the result, and what they paid -
 * and a rebuild from Moodle for students whose history did not come across
 * in the migration. Each Moodle course a student is enrolled in is placed in
 * the session its enrolment date falls in (the curriculum semester picks
 * the semester), recorded as a course registration, and each session gets
 * a standing at the level of its courses. Nothing that exists is changed.
 */
class StudentHistoryService
{
    public function __construct(
        private readonly MoodleEvidenceSource $moodle,
        private readonly AuditService $audit,
    ) {}

    /** @return list<array<string, mixed>> sessions, oldest first */
    public function history(Student $student): array
    {
        $student->loadMissing('user');
        $moodleGrades = [];
        try {
            $ev = $this->moodle->forUsers([$student->user_id => $student->user?->email])[$student->user_id] ?? null;
            foreach ($ev['courses'] ?? [] as $c) {
                foreach ($this->portalCoursesFor($c['moodleCourseId']) as $courseId) {
                    $moodleGrades[$courseId] = $c['grade'];
                }
            }
        } catch (Throwable) {
            // Moodle grades are a bonus here; the portal's own records stand alone.
        }

        $enrolments = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
            ->join('courses as c', 'c.id', '=', 'o.course_id')->leftJoin('levels as l', 'l.id', '=', 'c.level_id')
            ->where('e.student_id', $student->id)
            ->get(['e.id', 'e.status', 'e.enrolled_at', 'o.academic_session_id', 'e.semester_id', 'c.id as course_id', 'c.code', 'c.title', 'c.credit_units', 'l.numeric_value as level']);
        $grades = DB::table('grades as g')->leftJoin('grade_scales as s', 's.id', '=', 'g.grade_scale_id')->where('g.student_id', $student->id)
            ->get(['g.course_id', 'g.semester_id', 'g.total_score', 'g.status', 's.grade'])->keyBy(fn ($g) => $g->course_id.':'.$g->semester_id);
        $standings = DB::table('student_session_standings as st')->leftJoin('levels as l', 'l.id', '=', 'st.level_id')
            ->where('st.student_id', $student->id)->get(['st.academic_session_id', 'l.numeric_value as level', 'st.outcome', 'st.state', 'st.gpa', 'st.cgpa'])->keyBy('academic_session_id');
        $payments = DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')->leftJoin('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->where('i.user_id', $student->user_id)->where('p.status', 'COMPLETED')->where('p.is_test_mode', false)
            ->get(['p.id', 'p.reference_number', 'p.amount', 'p.paid_at', 'p.session_id', 'i.session_id as invoice_session_id', 'f.name as fee', 'f.category']);

        $sessionIds = collect([$student->entry_session_id])
            ->merge($enrolments->pluck('academic_session_id'))->merge($standings->keys())
            ->merge($payments->map(fn ($p) => $p->session_id ?? $p->invoice_session_id))->filter()->unique()->values();
        $sessions = DB::table('academic_sessions')->whereIn('id', $sessionIds)->orderBy('start_date')->get(['id', 'name', 'start_date', 'end_date', 'is_active']);
        $semesters = DB::table('semesters')->whereIn('academic_session_id', $sessionIds)->orderBy('start_date')->get(['id', 'academic_session_id', 'name']);

        $out = [];
        foreach ($sessions as $s) {
            $standing = $standings->get($s->id);
            $mine = $enrolments->where('academic_session_id', $s->id);
            $out[] = [
                'sessionId' => (int) $s->id,
                'name' => $s->name,
                'isActive' => (bool) $s->is_active,
                'isAdmissionSession' => (int) $s->id === (int) $student->entry_session_id,
                'level' => $standing?->level !== null ? (int) $standing->level : ($mine->max('level') !== null ? (int) $mine->max('level') : null),
                'standing' => $standing ? ['outcome' => $standing->outcome, 'state' => $standing->state, 'gpa' => $standing->gpa, 'cgpa' => $standing->cgpa] : null,
                'semesters' => $semesters->where('academic_session_id', $s->id)->map(fn ($sem) => [
                    'semesterId' => (int) $sem->id,
                    'name' => $sem->name,
                    'courses' => $mine->where('semester_id', $sem->id)->map(function ($e) use ($grades, $moodleGrades) {
                        $g = $grades->get($e->course_id.':'.$e->semester_id);

                        return [
                            'enrollmentId' => (int) $e->id, 'courseId' => (int) $e->course_id, 'code' => $e->code, 'title' => $e->title,
                            'creditUnits' => (int) $e->credit_units, 'level' => $e->level !== null ? (int) $e->level : null, 'status' => $e->status,
                            'result' => $g ? ['score' => $g->total_score !== null ? (float) $g->total_score : null, 'grade' => $g->grade, 'status' => $g->status] : null,
                            'moodleGrade' => $moodleGrades[$e->course_id] ?? null,
                        ];
                    })->values()->all(),
                ])->values()->all(),
                'payments' => $payments->filter(fn ($p) => (int) ($p->session_id ?? $p->invoice_session_id) === (int) $s->id)->map(fn ($p) => [
                    'id' => (int) $p->id, 'reference' => $p->reference_number, 'amount' => (float) $p->amount, 'paidAt' => $p->paid_at, 'fee' => $p->fee, 'category' => $p->category,
                ])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Add the registrations and session standings Moodle shows but the portal
     * lacks. Safe to run again.
     *
     * @return array{enrollmentsAdded: int, offeringsCreated: int, standingsAdded: int, skipped: list<string>}
     */
    public function rebuild(Student $student, int $actorId): array
    {
        $student->loadMissing(['user', 'program']);
        $ev = $this->moodle->forUsers([$student->user_id => $student->user?->email])[$student->user_id] ?? null;
        $result = ['enrollmentsAdded' => 0, 'offeringsCreated' => 0, 'standingsAdded' => 0, 'skipped' => []];
        if ($ev === null) {
            $result['skipped'][] = 'No Moodle account was found for this student.';

            return $result;
        }
        $mp = $student->program?->major_program_id;
        $taken = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
            ->where('e.student_id', $student->id)->pluck('o.course_id')->map(fn ($v) => (int) $v)->flip();
        $sessions = DB::table('academic_sessions')->whereNotNull('start_date')
            ->when($mp !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $mp)->orWhereNull('major_program_id')))
            ->orderBy('start_date')->get(['id', 'name', 'start_date', 'end_date', 'is_active']);
        $levelsBySession = [];

        DB::transaction(function () use ($ev, $student, $taken, $sessions, &$levelsBySession, &$result) {
            foreach ($ev['courses'] as $c) {
                $course = DB::table('moodle_sync_courses as m')->join('course_offerings as o', 'o.id', '=', 'm.course_offering_id')
                    ->join('courses as c', 'c.id', '=', 'o.course_id')->leftJoin('levels as l', 'l.id', '=', 'c.level_id')
                    ->where('m.moodle_course_id', $c['moodleCourseId'])->orderByDesc('m.id')
                    ->first(['c.id', 'c.code', 'c.curriculum_semester', 'l.numeric_value as level']);
                if ($course === null) {
                    $result['skipped'][] = "{$c['name']}: this Moodle course is not linked to a portal course.";

                    continue;
                }
                if ($taken->has((int) $course->id)) {
                    continue;
                }
                if ($c['enrolledAt'] === null) {
                    $result['skipped'][] = "{$course->code}: Moodle has no enrolment date.";

                    continue;
                }
                $date = Carbon::parse($c['enrolledAt']);
                $session = $sessions->first(fn ($s) => $date->between(Carbon::parse($s->start_date)->startOfDay(), Carbon::parse($s->end_date)->endOfDay()))
                    ?? $sessions->filter(fn ($s) => Carbon::parse($s->start_date)->lte($date))->last()
                    ?? $sessions->first();
                if ($session === null) {
                    $result['skipped'][] = "{$course->code}: no session to put it in.";

                    continue;
                }
                $semester = $this->semesterFor((int) $session->id, $course->curriculum_semester !== null ? (int) $course->curriculum_semester : null, $date);
                if ($semester === null) {
                    $result['skipped'][] = "{$course->code}: {$session->name} has no semesters.";

                    continue;
                }

                $offeringId = DB::table('course_offerings')->where('course_id', $course->id)->where('semester_id', $semester->id)->value('id');
                if ($offeringId === null) {
                    $offeringId = DB::table('course_offerings')->insertGetId(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id,
                        'status' => Carbon::parse($semester->end_date)->isPast() ? 'CLOSED' : 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
                    $result['offeringsCreated']++;
                }
                // The same Moodle course serves every session (2026-11-25).
                if (! DB::table('moodle_sync_courses')->where('course_offering_id', $offeringId)->exists()) {
                    $link = DB::table('moodle_sync_courses')->where('moodle_course_id', $c['moodleCourseId'])->orderByDesc('id')->first();
                    DB::table('moodle_sync_courses')->insert(['course_offering_id' => $offeringId, 'moodle_course_id' => $c['moodleCourseId'], 'moodle_category_id' => $link?->moodle_category_id,
                        'moodle_short_name' => $link?->moodle_short_name ?? $course->code, 'moodle_full_name' => $link?->moodle_full_name ?? $course->code,
                        'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH', 'last_sync_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('student_enrollments')->insertOrIgnore(['student_id' => $student->id, 'offering_id' => $offeringId, 'semester_id' => $semester->id,
                    'status' => 'ENROLLED', 'enrolled_at' => $date, 'created_at' => now(), 'updated_at' => now()]);
                $taken->put((int) $course->id, true);
                $result['enrollmentsAdded']++;
                if ($course->level !== null) {
                    $levelsBySession[(int) $session->id][] = (int) $course->level;
                }
            }

            // A standing per session, at the level of its courses.
            $ordered = $sessions->filter(fn ($s) => isset($levelsBySession[(int) $s->id]))->values();
            foreach ($ordered as $i => $s) {
                if (DB::table('student_session_standings')->where('student_id', $student->id)->where('academic_session_id', $s->id)->exists()) {
                    continue;
                }
                $level = max($levelsBySession[(int) $s->id]);
                $next = $ordered->get($i + 1);
                $nextLevel = $next !== null ? max($levelsBySession[(int) $next->id]) : null;
                $past = ! $s->is_active && Carbon::parse($s->end_date)->isPast();
                DB::table('student_session_standings')->insert([
                    'student_id' => $student->id, 'academic_session_id' => $s->id, 'program_id' => $student->program_id,
                    'level_id' => DB::table('levels')->where('numeric_value', $level)->value('id'),
                    'next_level_id' => $nextLevel !== null ? DB::table('levels')->where('numeric_value', $nextLevel)->value('id') : null,
                    'registration_status' => 'REGISTERED',
                    'outcome' => $past && $nextLevel !== null && $nextLevel > $level ? 'PROMOTED' : 'PENDING',
                    'state' => $past ? 'FINALIZED' : 'OPEN',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $result['standingsAdded']++;
            }
        });

        $this->audit->log(['userId' => $actorId, 'action' => 'REBUILD_HISTORY', 'entityType' => 'Student', 'entityId' => $student->id, 'newValues' => $result + ['source' => 'MOODLE']]);
        Log::info('Student history rebuilt from Moodle', ['studentId' => $student->id] + $result);

        return $result;
    }

    private function semesterFor(int $sessionId, ?int $curriculumSemester, Carbon $date): ?object
    {
        $semesters = DB::table('semesters')->where('academic_session_id', $sessionId)->orderBy('start_date')->get(['id', 'start_date', 'end_date']);
        if ($semesters->isEmpty()) {
            return null;
        }
        if ($curriculumSemester !== null && $semesters->count() >= $curriculumSemester && $curriculumSemester >= 1) {
            return $semesters->get($curriculumSemester - 1);
        }

        return $semesters->first(fn ($s) => $date->between(Carbon::parse($s->start_date)->startOfDay(), Carbon::parse($s->end_date)->endOfDay())) ?? $semesters->first();
    }

    /** @return list<int> */
    private function portalCoursesFor(int $moodleCourseId): array
    {
        return DB::table('moodle_sync_courses as m')->join('course_offerings as o', 'o.id', '=', 'm.course_offering_id')
            ->where('m.moodle_course_id', $moodleCourseId)->distinct()->pluck('o.course_id')->map(fn ($v) => (int) $v)->all();
    }
}
