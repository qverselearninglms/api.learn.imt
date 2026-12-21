<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\Result\Support\HistoryOfferings;
use App\Modules\User\Services\StudentRecordsCheckService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * History repair (2026-11-29): puts the old portal's history in the right
 * place, in one pass that can be previewed (everything runs in a
 * transaction that is rolled back) and then applied.
 *
 *  1. Old payments tagged to a person whose old-portal link was removed are
 *     untagged (never recorded as paid, so nothing else changes).
 *  2. Old-portal results go to their real semester: the old portal wrote
 *     "1SM"/"2SM", which the import did not read, so every result landed in
 *     the first semester.
 *  3. A result on a course outside the student's curriculum moves to the
 *     curriculum course with the same code (ECO 113 -> IMT-ECO 113).
 *  4. Every graded course gets an offering for its semester.
 *  5. Registrations in past sessions: kept when graded there; removed when
 *     the course was graded in the other semester, was already passed in
 *     an earlier session (an LMS course reused across sessions), or was a
 *     curriculum guess in a session where the old portal's results show
 *     what was actually taken.
 *  6. Every result in a past session gets its registration (HISTORY).
 *  7. Old Credo payments whose payer id is an old *users* row (students
 *     imported from Excel) are credited to that student.
 *  8. Session records and GPA/CGPA for every student touched.
 *
 * Nothing is sent to Moodle.
 */
class HistoryRepairService
{
    private array $actions = [];

    private array $problems = [];

    /** @var array<int, true> */
    private array $touched = [];

    private int $skippedOld = 0;

    public function __construct(
        private readonly AuditService $audit,
        private readonly StudentRecordsCheckService $records,
        private readonly CredoArchiveService $credo,
    ) {}

    /** @return array<string, mixed> */
    public function run(bool $apply, User $actor): array
    {
        $active = AcademicSession::query()->where('is_active', true)->orderByDesc('start_date')->first();
        abort_if($active === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'There is no active session.');
        $upTo = AcademicSession::query()->where('start_date', '<', $active->start_date)->orderByDesc('start_date')->first();
        abort_if($upTo === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'There is no session before the active one.');
        $past = AcademicSession::query()->where('start_date', '<', $active->start_date)->pluck('start_date', 'id');

        $this->actions = $this->problems = $this->touched = [];
        $this->skippedOld = 0;
        DB::beginTransaction();
        try {
            $this->detachUnlinkedPayments();
            $this->fixOrphanResults();
            $this->fixResultSemesters();
            $this->fixResultCourses();
            $this->ensureOfferings();
            $this->cleanRegistrations($past);
            $this->registerResults($past);
            $this->creditUsersTablePayments($actor);
            $records = $this->touched === [] ? null : [
                'setRecords' => $this->records->fix('set_records', array_keys($this->touched), $upTo, $actor)['done'],
                'gpa' => $this->records->fix('recalculate_gpa', array_keys($this->touched), $upTo, $actor)['done'],
            ];
            if ($apply) {
                $this->audit->log(['userId' => $actor->id, 'action' => 'HISTORY_REPAIR', 'entityType' => 'AcademicSession', 'entityId' => $upTo->id,
                    'newValues' => ['counts' => $this->counts(), 'students' => array_keys($this->touched)]]);
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'applied' => $apply,
            'upTo' => $upTo->name,
            'counts' => $this->counts(),
            'records' => $records,
            'students' => $this->byStudent(),
            'other' => array_values(array_filter($this->actions, fn ($a) => $a['studentId'] === null)),
            'problems' => $this->problems,
        ];
    }

    // ------------------------------------------------------------ steps

    private function detachUnlinkedPayments(): void
    {
        $rows = DB::table('legacy_credo_payments as c')->whereNotNull('c.user_id')->whereNull('c.payment_id')->whereNotNull('c.legacy_person_table')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('legacy_id_map as m')
                ->whereColumn('m.legacy_table', 'c.legacy_person_table')->whereRaw('m.legacy_id = CAST(c.legacy_user_id AS CHAR)')
                ->where('m.new_table', 'users')->whereColumn('m.new_id', 'c.user_id'))
            ->get(['c.id', 'c.user_id', 'c.reference', 'c.amount', 'c.legacy_person_table', 'c.legacy_user_id']);
        foreach ($rows as $r) {
            DB::table('legacy_credo_payments')->where('id', $r->id)->update(['user_id' => null, 'import_status' => 'NO_PERSON', 'updated_at' => now()]);
            $this->act(null, 'PAYMENT_UNTAGGED', "Credo {$r->reference} (".number_format((float) $r->amount).") came through {$r->legacy_person_table} #{$r->legacy_user_id}, which is no longer linked to user #{$r->user_id}: untagged.");
        }
    }

    /**
     * Results whose course no longer exists (2026-11-29): grades have no
     * foreign key on course_id, so deleting a duplicate course left its
     * results pointing at nothing, hidden everywhere. The old portal's copy
     * of the result names the course; it goes to the curriculum course with
     * that code.
     */
    private function fixOrphanResults(): void
    {
        $orphans = DB::table('grades as g')->leftJoin('courses as c', 'c.id', '=', 'g.course_id')->join('students as s', 's.id', '=', 'g.student_id')
            ->whereNull('c.id')->get(['g.id', 'g.student_id', 'g.course_id', 'g.semester_id', 'g.flags', 's.program_id']);
        $curricula = [];
        foreach ($orphans as $g) {
            $rid = json_decode((string) $g->flags, true)['legacyResultId'] ?? null;
            $data = $rid !== null ? (json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', 'student_results')->where('legacy_id', (string) $rid)->value('data'), true) ?: []) : [];
            $code = $data['course_code'] ?? null;
            if ($code === null || $g->program_id === null) {
                $this->problem($g->student_id, "Result #{$g->id} is on course #{$g->course_id}, which no longer exists, and the old portal's copy does not say which course it was.");

                continue;
            }
            $curricula[$g->program_id] ??= DB::table('program_courses as pc')->join('courses as c', 'c.id', '=', 'pc.course_id')
                ->where('pc.program_id', $g->program_id)->get(['c.id', 'c.code']);
            $match = $curricula[$g->program_id]->first(fn ($c) => self::norm($c->code) === self::norm($code));
            if ($match === null) {
                $this->problem($g->student_id, "Result #{$g->id} ($code) is on a course that no longer exists, and no curriculum course has that code.");

                continue;
            }
            if (DB::table('grades')->where('student_id', $g->student_id)->where('course_id', $match->id)->where('semester_id', $g->semester_id)->exists()) {
                $this->problem($g->student_id, "Result #{$g->id} ($code): the student already has a {$match->code} grade in that semester.");

                continue;
            }
            DB::table('grades')->where('id', $g->id)->update(['course_id' => $match->id, 'updated_at' => now()]);
            $this->act($g->student_id, 'RESULT_COURSE', "$code result (its course #{$g->course_id} was deleted) moved to the curriculum course {$match->code}.");
        }
    }

    private function fixResultSemesters(): void
    {
        $semesters = $this->semesters();
        foreach ($this->legacyGrades() as $g) {
            $data = json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', 'student_results')->where('legacy_id', (string) $g->legacy_id)->value('data'), true) ?: [];
            $n = LegacyValues::semester($data['semester'] ?? null) ?? ($g->curriculum_semester !== null ? (int) $g->curriculum_semester : null);
            [$sessionId, $current] = $semesters['index'][(int) $g->semester_id] ?? [null, null];
            if ($n === null || $sessionId === null || $n === $current) {
                continue;
            }
            $target = $semesters['bySession'][$sessionId][$n - 1] ?? null;
            if ($target === null) {
                $this->problem($g->student_id, "{$g->code}: semester $n of its session does not exist.");

                continue;
            }
            if (DB::table('grades')->where('student_id', $g->student_id)->where('course_id', $g->course_id)->where('semester_id', $target)->exists()) {
                $this->problem($g->student_id, "{$g->code}: a grade already exists in semester $n; the old-portal one (#{$g->id}) was left in semester $current.");

                continue;
            }
            DB::table('grades')->where('id', $g->id)->update(['semester_id' => $target, 'updated_at' => now()]);
            $this->act($g->student_id, 'RESULT_SEMESTER', "{$g->code}: moved from semester $current to semester $n (old portal: ".($data['semester'] ?? 'curriculum').').');
        }
    }

    private function fixResultCourses(): void
    {
        $curricula = [];
        // Every result, not only the old portal's (2026-11-29): some sat on
        // courses no longer in the catalogue (old codes), hidden everywhere.
        $all = DB::table('grades as g')->join('courses as c', 'c.id', '=', 'g.course_id')->join('students as s', 's.id', '=', 'g.student_id')
            ->get(['g.id', 'g.student_id', 'g.course_id', 'g.semester_id', 'c.code', 's.program_id']);
        foreach ($all as $g) {
            if ($g->program_id === null) {
                continue;
            }
            $curricula[$g->program_id] ??= DB::table('program_courses as pc')->join('courses as c', 'c.id', '=', 'pc.course_id')
                ->where('pc.program_id', $g->program_id)->get(['c.id', 'c.code'])->keyBy('id');
            $curriculum = $curricula[$g->program_id];
            if ($curriculum->has($g->course_id)) {
                continue;
            }
            $match = $curriculum->first(fn ($c) => self::norm($c->code) === self::norm($g->code));
            if ($match === null) {
                $this->problem($g->student_id, "Result on {$g->code} (course #{$g->course_id}): not on the student's curriculum and no curriculum course has that code.");

                continue;
            }
            if (DB::table('grades')->where('student_id', $g->student_id)->where('course_id', $match->id)->where('semester_id', $g->semester_id)->exists()) {
                $this->problem($g->student_id, "{$g->code}: the student already has a grade for {$match->code} in that semester.");

                continue;
            }
            DB::table('grades')->where('id', $g->id)->update(['course_id' => $match->id, 'updated_at' => now()]);
            $this->act($g->student_id, 'RESULT_COURSE', "{$g->code} result moved to the curriculum course {$match->code}.");
        }
    }

    private function ensureOfferings(): void
    {
        $missing = DB::table('grades as g')->join('courses as c', 'c.id', '=', 'g.course_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('course_offerings as o')->whereColumn('o.course_id', 'g.course_id')->whereColumn('o.semester_id', 'g.semester_id'))
            ->select('g.course_id', 'g.semester_id')->distinct()->get();
        foreach ($missing as $m) {
            HistoryOfferings::ensure((int) $m->course_id, (int) $m->semester_id);
            $this->act(null, 'OFFERING', "Offering added for course #{$m->course_id} in semester #{$m->semester_id}.");
        }
    }

    /** @param Collection<int, mixed> $past session id => start date */
    private function cleanRegistrations(Collection $past): void
    {
        $sessionIds = $past->keys()->all();
        $regs = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->join('semesters as sm', 'sm.id', '=', 'e.semester_id')
            ->join('courses as c', 'c.id', '=', 'o.course_id')->join('academic_sessions as a', 'a.id', '=', 'sm.academic_session_id')
            ->whereIn('sm.academic_session_id', $sessionIds)->whereIn('e.status', ['ENROLLED', 'COMPLETED'])
            ->get(['e.id', 'e.student_id', 'o.course_id', 'c.code', 'e.semester_id', 'e.source', 'sm.academic_session_id', 'a.name as session', 'a.start_date']);
        $grades = DB::table('grades as g')->join('semesters as sm', 'sm.id', '=', 'g.semester_id')->join('academic_sessions as a', 'a.id', '=', 'sm.academic_session_id')
            ->whereIn('g.student_id', $regs->pluck('student_id')->unique()->all() ?: [0])
            ->get(['g.student_id', 'g.course_id', 'g.semester_id', 'g.grade_point', 'g.status', 'g.flags', 'sm.academic_session_id', 'a.name as session', 'a.start_date'])
            ->groupBy('student_id');

        $delete = [];
        foreach ($regs as $r) {
            $mine = $grades->get($r->student_id, collect());
            if ($mine->contains(fn ($g) => (int) $g->course_id === (int) $r->course_id && (int) $g->semester_id === (int) $r->semester_id)) {
                continue;
            }
            $why = null;
            if ($mine->contains(fn ($g) => (int) $g->course_id === (int) $r->course_id && (int) $g->academic_session_id === (int) $r->academic_session_id)) {
                $why = 'graded in the other semester of that session';
            } elseif (($passed = $mine->first(fn ($g) => (int) $g->course_id === (int) $r->course_id && $g->status === 'PUBLISHED' && (float) $g->grade_point > 0 && $g->start_date < $r->start_date)) !== null) {
                $why = "already passed in {$passed->session} (an LMS course reused across sessions)";
            } elseif ($r->source === 'HISTORY' && $mine->contains(fn ($g) => (int) $g->academic_session_id === (int) $r->academic_session_id && str_contains((string) $g->flags, 'legacyResultId'))) {
                $why = 'a curriculum guess; the old portal\'s results show the courses taken that session';
            }
            if ($why !== null) {
                $delete[] = $r->id;
                $this->act($r->student_id, 'REGISTRATION_REMOVED', "{$r->code} in {$r->session} (semester #{$r->semester_id}): $why.");
            }
        }
        foreach (array_chunk($delete, 500) as $chunk) {
            DB::table('student_enrollments')->whereIn('id', $chunk)->delete();
        }
    }

    /** @param Collection<int, mixed> $past */
    private function registerResults(Collection $past): void
    {
        $rows = DB::table('grades as g')->join('semesters as sm', 'sm.id', '=', 'g.semester_id')->join('courses as c', 'c.id', '=', 'g.course_id')
            ->join('academic_sessions as a', 'a.id', '=', 'sm.academic_session_id')
            ->whereIn('sm.academic_session_id', $past->keys()->all())
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
                ->whereColumn('e.student_id', 'g.student_id')->whereColumn('o.course_id', 'g.course_id')->whereColumn('e.semester_id', 'g.semester_id'))
            ->get(['g.student_id', 'g.course_id', 'g.semester_id', 'sm.start_date', 'c.code', 'a.name as session']);
        foreach ($rows as $r) {
            [$offeringId] = HistoryOfferings::ensure((int) $r->course_id, (int) $r->semester_id);
            $n = DB::table('student_enrollments')->insertOrIgnore(['student_id' => $r->student_id, 'offering_id' => $offeringId, 'semester_id' => $r->semester_id,
                'status' => 'ENROLLED', 'source' => 'HISTORY', 'enrolled_at' => $r->start_date ?? now(), 'created_at' => now(), 'updated_at' => now()]);
            $n > 0
                ? $this->act($r->student_id, 'REGISTRATION_ADDED', "{$r->code} in {$r->session} (semester #{$r->semester_id}), from the result.")
                : $this->problem($r->student_id, "{$r->code} in {$r->session}: a dropped or withdrawn registration is in the way; left as it is.");
        }
    }

    private function creditUsersTablePayments(User $actor): void
    {
        $rows = DB::table('legacy_credo_payments')->where('source_table', 'payment_logs')->where('import_status', 'NO_PERSON')->whereNull('payment_id')->whereNotNull('legacy_user_id')->get();
        foreach ($rows as $r) {
            $userId = DB::table('legacy_id_map')->where('legacy_table', 'users')->where('legacy_id', (string) $r->legacy_user_id)->where('entity', 'user')->value('new_id');
            if ($userId === null) {
                continue;   // no old users row of that id was imported (deleted or test accounts)
            }
            $other = DB::table('legacy_id_map')->where('legacy_table', 'application_payments')->where('legacy_id', (string) $r->legacy_user_id)->where('entity', 'user')->value('new_id');
            if ($other !== null && (int) $other !== (int) $userId) {
                $this->problem(null, "Credo {$r->reference}: payer id {$r->legacy_user_id} is a different person in each old table; not credited.");

                continue;
            }
            // The old portal re-imported its users table (18-19 Nov 2024), so an
            // earlier payment's payer id belonged to someone else then.
            $old = json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', 'users')->where('legacy_id', (string) $r->legacy_user_id)->value('data'), true) ?: [];
            $since = $old['created_at'] ?? null;
            if ($since === null || $r->legacy_created_at === null || Carbon::parse($r->legacy_created_at)->lt(Carbon::parse($since))) {
                $this->skippedOld++;

                continue;
            }
            $student = DB::table('students')->where('user_id', $userId)->first(['id', 'program_id']);
            $who = DB::table('users')->where('id', $userId)->first(['first_name', 'last_name', 'email']);
            $name = trim(($who->first_name ?? '').' '.($who->last_name ?? ''));
            if ($student === null) {
                $this->problem(null, "Credo {$r->reference} (".number_format((float) $r->amount).", {$r->payment_type}, ".substr((string) $r->legacy_created_at, 0, 10).") belongs to $name ({$who?->email}), who is not a student: left for you.");

                continue;
            }
            $session = $this->sessionFor($r->legacy_created_at);
            $fee = $this->feeFor((string) $r->fee_category, $session, (float) $r->amount);
            if ($fee === null) {
                $this->problem($student->id, "Credo {$r->reference}: no {$r->fee_category} fee type to credit it to.");

                continue;
            }
            try {
                $res = $this->credo->credit((int) $r->id, (int) $userId, (int) $fee->id, $session?->id, $actor);
                $this->touched[(int) $student->id] = true;
                $this->act($student->id, 'PAYMENT_CREDITED', "Credo {$r->reference}: ".number_format((float) $r->amount)." ({$r->payment_type}, ".substr((string) $r->legacy_created_at, 0, 10).") credited to {$fee->name}".($session ? " {$session->name}" : '').'; invoice now '.($res['invoiceStatus'] ?? '?').'.');
            } catch (Throwable $e) {
                $this->problem($student->id, "Credo {$r->reference}: not credited ({$e->getMessage()}).");
            }
        }
    }

    // ------------------------------------------------------------ helpers

    /** @return Collection<int, object> old-portal grades with their course, student programme and old result id */
    private function legacyGrades(): Collection
    {
        return DB::table('grades as g')->join('courses as c', 'c.id', '=', 'g.course_id')->join('students as s', 's.id', '=', 'g.student_id')
            ->whereRaw("JSON_EXTRACT(g.flags, '$.legacyResultId') IS NOT NULL")
            ->get(['g.id', 'g.student_id', 'g.course_id', 'g.semester_id', 'c.code', 'c.curriculum_semester', 's.program_id',
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(g.flags, '$.legacyResultId')) as legacy_id")]);
    }

    /** @return array{bySession: array<int, list<int>>, index: array<int, array{0: int, 1: int}>} */
    private function semesters(): array
    {
        $bySession = [];
        $index = [];
        foreach (DB::table('semesters')->orderBy('start_date')->orderBy('id')->get(['id', 'academic_session_id']) as $s) {
            $bySession[(int) $s->academic_session_id][] = (int) $s->id;
            $index[(int) $s->id] = [(int) $s->academic_session_id, count($bySession[(int) $s->academic_session_id])];
        }

        return ['bySession' => $bySession, 'index' => $index];
    }

    private function sessionFor(?string $date): ?AcademicSession
    {
        if ($date === null) {
            return null;
        }
        $d = Carbon::parse($date);

        return AcademicSession::query()->where('start_date', '<=', $d)->where('end_date', '>=', $d)->orderByDesc('start_date')->first()
            ?? AcademicSession::query()->where('start_date', '<=', $d)->orderByDesc('start_date')->first()
            ?? AcademicSession::query()->orderBy('start_date')->first();
    }

    private function feeFor(string $category, ?AcademicSession $session, float $amount): ?object
    {
        return DB::table('fee_types')->where('category', $category)
            ->where(fn ($q) => $q->whereNull('description')->orWhere('description', '!=', \App\Modules\LegacyMigration\Support\FeeTypes::PLACEHOLDER))
            ->when($session !== null, fn ($q) => $q->where(fn ($w) => $w->where('session_id', $session->id)->orWhereNull('session_id')))
            ->orderByRaw('CASE WHEN session_id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN ABS(amount - ?) < 0.5 THEN 0 ELSE 1 END', [$amount])
            ->orderByDesc('is_active')->orderBy('id')
            ->first(['id', 'name', 'amount']);
    }

    private static function norm(?string $code): string
    {
        return Str::upper(preg_replace('/^(?:' . implode('|', \App\Modules\MoodleSync\Support\CourseSync::INSTITUTION_PREFIXES) . ')-/i', '', preg_replace('/[\s\x{00A0}]+/u', '', (string) $code)));
    }

    private function act(?int $studentId, string $type, string $detail): void
    {
        if ($studentId !== null) {
            $this->touched[$studentId] = true;
        }
        $this->actions[] = ['studentId' => $studentId, 'type' => $type, 'detail' => $detail];
    }

    private function problem(?int $studentId, string $detail): void
    {
        $this->problems[] = ['studentId' => $studentId, 'detail' => $detail];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return array_count_values(array_column($this->actions, 'type')) + ['problems' => count($this->problems), 'paymentsBeforePayerExisted' => $this->skippedOld];
    }

    /** @return list<array<string, mixed>> */
    private function byStudent(): array
    {
        $ids = array_keys($this->touched);
        $names = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->whereIn('s.id', $ids ?: [0])
            ->get(['s.id', 's.matric_number', 'u.first_name', 'u.last_name', 'u.email'])->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $n = $names->get($id);
            $out[] = [
                'studentId' => $id, 'name' => trim(($n->first_name ?? '').' '.($n->last_name ?? '')), 'matricNumber' => $n->matric_number ?? null, 'email' => $n->email ?? null,
                'actions' => array_values(array_map(fn ($a) => ['type' => $a['type'], 'detail' => $a['detail']], array_filter($this->actions, fn ($a) => $a['studentId'] === $id))),
                'problems' => array_values(array_column(array_filter($this->problems, fn ($p) => $p['studentId'] === $id), 'detail')),
            ];
        }

        return $out;
    }
}
