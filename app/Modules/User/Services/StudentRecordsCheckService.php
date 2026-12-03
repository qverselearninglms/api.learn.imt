<?php

namespace App\Modules\User\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Admission\Services\EntryLevelResolver;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Services\GradePullService;
use App\Modules\Result\Support\HistoryOfferings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Student records check (2026-11-28). For each student, session by session
 * from the session they were admitted into up to a chosen session (e.g.
 * 2024/2025 → 2025/2026), are their records where they should be?
 *
 *  - a session record (standing) at the expected level: their entry level in
 *    their first session (100, or 200 for direct entry), one up each session
 *    after, never above their programme's final level;
 *  - course registrations, and a grade for each (published);
 *  - application and acceptance fees paid (admission session) and tuition
 *    invoiced and paid each session, with what is still outstanding;
 *  - their current level.
 *
 * A session with no record at all (no standing, registration or tuition) is a
 * GAP: dropped, deferred, or missing data. It is flagged for an admin to
 * decide, never filled in. A student is READY when nothing blocking is
 * flagged; only READY students are moved on by the move-on repair, unless an
 * admin overrides one.
 *
 * Fixes (fix()): rebuild registrations from Moodle (StudentHistoryService),
 * pull grades from Moodle for the affected semesters (GradePullService),
 * and set the session records and current level. Grades and payments from
 * the old portal come in through Legacy Migration (Results, Payments).
 */
class StudentRecordsCheckService
{
    public const BLOCKING = ['NO_ADMISSION_SESSION', 'GAP', 'MISSING_RECORD', 'LEVEL_MISMATCH', 'NO_REGISTRATIONS', 'MISSING_GRADES',
        'NO_APPLICATION_FEE', 'NO_ACCEPTANCE_FEE', 'NO_TUITION', 'CURRENT_LEVEL'];

    public const ACTIONS = ['rebuild_moodle', 'set_records', 'pull_grades', 'correct_invoices', 'build_from_curriculum', 'rebuild_from_results', 'recalculate_gpa', 'carry_credit'];

    /** @var Collection<int, Level>|null */
    private ?Collection $levels = null;

    public function __construct(
        private readonly ActiveTermResolver $terms,
        private readonly EntryLevelResolver $entryLevels,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  list<int>|null  $majorProgramIds  null = all
     * @param  array{ready?: bool|null, flag?: string|null, search?: string|null, status?: string|null}  $filters
     * @return array{upTo: array<string, mixed>, summary: array<string, mixed>, students: list<array<string, mixed>>}
     */
    public function check(AcademicSession $upTo, ?array $majorProgramIds, array $filters = []): array
    {
        $rows = collect();
        $search = trim((string) ($filters['search'] ?? ''));
        Student::query()
            ->whereHas('user', fn ($q) => $q->whereNull('deleted_at'))
            ->when($majorProgramIds !== null, fn ($q) => $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $majorProgramIds ?: [0])))
            // Dropped (WITHDRAWN) students are skipped unless asked for by status (2026-12-01).
            ->when(($filters['status'] ?? null) !== null, fn ($q) => $q->where('status', $filters['status']), fn ($q) => $q->where('status', '!=', 'WITHDRAWN'))
            ->when($search !== '', fn ($q) => $q->search($search))
            ->with(['user', 'program.majorProgram', 'currentLevel'])
            ->chunkById(300, function ($students) use ($upTo, &$rows) {
                foreach ($this->forStudents($upTo, $students) as $row) {
                    // Admitted after the session checked: a new entrant there, nothing to check yet.
                    if (! $row['admittedLater']) {
                        $rows->push($row);
                    }
                }
            });

        $flagCounts = [];
        foreach ($rows as $r) {
            foreach (array_unique(array_column($r['flags'], 'code')) as $c) {
                $flagCounts[$c] = ($flagCounts[$c] ?? 0) + 1;
            }
        }
        $filtered = $rows
            ->when(isset($filters['ready']) && $filters['ready'] !== null, fn ($c) => $c->where('ready', (bool) $filters['ready']))
            ->when(! empty($filters['flag']), fn ($c) => $c->filter(fn ($r) => in_array($filters['flag'], array_column($r['flags'], 'code'), true)));

        return [
            'upTo' => ['id' => $upTo->id, 'name' => $upTo->name],
            'summary' => ['students' => $rows->count(), 'ready' => $rows->where('ready', true)->count(), 'notReady' => $rows->where('ready', false)->count(), 'flags' => $flagCounts],
            'students' => $filtered->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return array<int, array<string, mixed>> keyed by student id
     */
    public function forStudents(AcademicSession $upTo, Collection $students): array
    {
        if ($students->isEmpty()) {
            return [];
        }
        $students->loadMissing(['user', 'program.majorProgram', 'currentLevel']);
        $ids = $students->pluck('id')->all();
        $userIds = $students->pluck('user_id')->all();

        $standings = DB::table('student_session_standings')->whereIn('student_id', $ids)->get(['student_id', 'academic_session_id', 'level_id', 'state', 'outcome'])
            ->groupBy('student_id')->map(fn ($g) => $g->keyBy('academic_session_id'));
        $regs = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
            ->whereIn('e.student_id', $ids)->whereIn('e.status', ['ENROLLED', 'COMPLETED'])
            ->get(['e.student_id', 'o.academic_session_id', 'o.course_id', 'e.semester_id', 'o.id as offering_id']);
        $allGrades = DB::table('grades as g')->join('semesters as sm', 'sm.id', '=', 'g.semester_id')->whereIn('g.student_id', $ids)
            ->get(['g.student_id', 'g.course_id', 'g.semester_id', 'g.status', 'sm.academic_session_id']);
        $grades = $allGrades->keyBy(fn ($g) => "{$g->student_id}:{$g->course_id}:{$g->semester_id}");
        $gradesByStudent = $allGrades->groupBy('student_id');
        $invoices = DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->whereIn('i.user_id', $userIds)->where('i.status', '!=', 'CANCELLED')
            ->get(['i.id', 'i.user_id', 'f.category', 'f.name as fee', DB::raw('f.amount as price'), 'f.description', DB::raw('coalesce(i.session_id, f.session_id) as session_id'), 'i.amount', 'i.amount_paid', 'i.status', 'i.invoice_number']);

        $out = [];
        foreach ($students as $s) {
            $out[$s->id] = $this->row($s, $upTo, $standings->get($s->id, collect()), $regs->where('student_id', $s->id), $grades, $invoices->where('user_id', $s->user_id), $gradesByStudent->get($s->id, collect()));
        }

        return $out;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<string, mixed>
     */
    public function fix(string $action, array $studentIds, AcademicSession $upTo, User $actor): array
    {
        $students = Student::query()->whereIn('id', $studentIds)->with(['user', 'program.majorProgram', 'currentLevel'])->get();
        $rows = $this->forStudents($upTo, $students);
        $out = ['action' => $action, 'students' => $students->count(), 'done' => 0, 'details' => []];

        foreach ($students as $s) {
            $row = $rows[$s->id] ?? null;
            if ($row === null) {
                continue;
            }
            try {
                $detail = match ($action) {
                    'rebuild_moodle' => app(StudentHistoryService::class)->rebuild($s, $actor->id),
                    'set_records' => $this->setRecords($s, $row, $upTo, $actor),
                    'correct_invoices' => $this->correctInvoices($s, $row, $actor),
                    'carry_credit' => $this->carryCredit($s, $actor),
                    'build_from_curriculum' => $this->buildFromCurriculum($s, $row, $upTo, $actor),
                    'rebuild_from_results' => $this->rebuildFromResults($s, $upTo, $actor),
                    'recalculate_gpa' => $this->recalculateGpa($s, $actor),
                    default => null,
                };
                if ($detail !== null) {
                    $out['done']++;
                    $out['details'][] = ['studentId' => $s->id, 'name' => $row['name']] + $detail;
                }
            } catch (Throwable $e) {
                $out['details'][] = ['studentId' => $s->id, 'name' => $row['name'], 'error' => $e->getMessage()];
                Log::warning('Records fix failed', ['action' => $action, 'studentId' => $s->id, 'error' => $e->getMessage()]);
            }
        }

        if ($action === 'pull_grades') {
            $pulled = $this->pullGrades($students, $upTo, $actor);
            $out['gradePullJobs'] = $pulled['gradePullJobs'];
            $out['done'] = $pulled['done'];
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'RECORDS_FIX', 'entityType' => 'AcademicSession', 'entityId' => $upTo->id,
            'newValues' => ['action' => $action, 'students' => $studentIds, 'done' => $out['done']]]);

        return $out;
    }

    // ------------------------------------------------------------------

    private function row(Student $s, AcademicSession $upTo, Collection $standings, Collection $regs, Collection $grades, Collection $invoices, ?Collection $myGrades = null): array
    {
        $flags = [];
        $flag = function (string $code, string $message, ?string $session = null, ?string $fix = null) use (&$flags) {
            $flags[] = ['code' => $code, 'message' => $message, 'session' => $session, 'blocking' => in_array($code, self::BLOCKING, true), 'fix' => $fix];
        };

        $entry = $this->terms->entrySession($s);
        $entryLevel = $this->level($this->entryLevelId($s));
        $admittedLater = $entry !== null && $entry->id !== $upTo->id && $entry->start_date > $upTo->start_date;
        $duration = (int) ($s->program?->duration_years ?? 0);
        $sessions = [];

        if ($entry === null) {
            $flag('NO_ADMISSION_SESSION', 'The session they were admitted into is not known: set it on Student Placement.', null, 'PLACEMENT');
        } else {
            $mp = $s->program?->major_program_id;
            $list = AcademicSession::query()->where('start_date', '>=', $entry->start_date)->where('start_date', '<=', $upTo->start_date)
                ->when($mp !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $mp)->orWhereNull('major_program_id')))
                ->orderBy('start_date')->get(['id', 'name', 'start_date']);

            foreach ($list as $i => $session) {
                $expected = $entryLevel !== null ? $this->levelAt($entryLevel, $i, $duration) : null;
                $standing = $standings->get($session->id);
                $sessionRegs = $regs->where('academic_session_id', $session->id);
                $tuition = $invoices->where('category', 'TUITION')->where('session_id', $session->id);
                $invoiced = (float) $tuition->sum('amount');
                $paid = (float) $tuition->sum('amount_paid');
                $isLatest = $session->id === $upTo->id;
                $missingGrades = $unpublished = 0;
                foreach ($sessionRegs as $r) {
                    $g = $grades->get("{$s->id}:{$r->course_id}:{$r->semester_id}");
                    $g === null ? $missingGrades++ : ($g->status !== 'PUBLISHED' ? $unpublished++ : null);
                }
                // Results with no registration (2026-11-29): old-portal results came in without one.
                $sessionResults = ($myGrades ?? collect())->where('academic_session_id', $session->id);
                $unregistered = $sessionResults->filter(fn ($g) => ! $sessionRegs->contains(fn ($r) => (int) $r->course_id === (int) $g->course_id && (int) $r->semester_id === (int) $g->semester_id))->count();
                $gap = $standing === null && $sessionRegs->isEmpty() && $tuition->isEmpty() && $sessionResults->isEmpty();

                if ($gap) {
                    $flag('GAP', "No records at all in {$session->name}: dropped, deferred, or data missing? If they studied that session, build it from the curriculum; otherwise decide on Student Placement.", $session->name, $isLatest ? 'DECIDE' : 'CURRICULUM');
                } else {
                    if ($standing === null) {
                        $flag('MISSING_RECORD', "No session record in {$session->name}.", $session->name, 'RECORDS');
                    } elseif ($expected !== null && (int) $standing->level_id !== $expected->id) {
                        $flag('LEVEL_MISMATCH', "{$session->name} record says ".($this->level((int) $standing->level_id)?->name ?? '?').", expected {$expected->name}.", $session->name, 'RECORDS');
                    }
                    if ($sessionRegs->isEmpty()) {
                        $unregistered > 0 && ! $isLatest
                            ? $flag('NO_REGISTRATIONS', "No course registrations in {$session->name}, but $unregistered result(s) there: rebuild them from the results.", $session->name, 'RESULTS')
                            : $flag('NO_REGISTRATIONS', "No course registrations in {$session->name}.", $session->name, $isLatest ? 'MOODLE' : 'CURRICULUM');
                    } elseif ($unregistered > 0 && ! $isLatest) {
                        $flag('RESULTS_NOT_REGISTERED', "$unregistered result(s) in {$session->name} have no course registration.", $session->name, 'RESULTS');
                    }
                    if ($missingGrades > 0) {
                        $isLatest
                            ? $flag('GRADING_IN_PROGRESS', "$missingGrades course(s) in {$session->name} have no grade yet.", $session->name)
                            : $flag('MISSING_GRADES', "$missingGrades course(s) in {$session->name} have no grade.", $session->name, 'GRADES');
                    }
                    if ($unpublished > 0 && ! $isLatest) {
                        $flag('UNPUBLISHED_GRADES', "$unpublished grade(s) in {$session->name} are not published.", $session->name, 'PUBLISH');
                    }
                    if ($tuition->isEmpty() || $paid <= 0) {
                        $flag('NO_TUITION', "No tuition paid for {$session->name}.", $session->name, 'PAYMENTS');
                    } elseif ($paid + 0.01 < $invoiced) {
                        $flag('TUITION_OUTSTANDING', 'Tuition outstanding for '.$session->name.': '.number_format($invoiced - $paid, 2).'.', $session->name, 'PAYMENTS');
                    }
                }

                $sessions[] = [
                    'id' => $session->id, 'name' => $session->name, 'gap' => $gap,
                    'expectedLevel' => $expected?->name,
                    'recordLevel' => $standing !== null ? $this->level((int) $standing->level_id)?->name : null,
                    'registrations' => $sessionRegs->count(), 'results' => $sessionResults->count(), 'missingGrades' => $missingGrades, 'unpublishedGrades' => $unpublished,
                    'tuition' => ['invoiced' => $invoiced, 'paid' => $paid, 'outstanding' => max(0, round($invoiced - $paid, 2))],
                ];
            }
        }

        foreach ($admittedLater ? [] : ['APPLICATION' => 'NO_APPLICATION_FEE', 'ACCEPTANCE' => 'NO_ACCEPTANCE_FEE'] as $category => $code) {
            if ((float) $invoices->where('category', $category)->sum('amount_paid') <= 0 && $invoices->where('category', $category)->where('status', 'PAID')->isEmpty()) {
                $flag($code, ucfirst(strtolower($category)).' fee not paid (admission session).', $entry?->name, 'PAYMENTS');
            }
        }

        // Invoices below their fee's price (2026-11-28): made when the price
        // was lower, and kept once something was paid (e.g. a 97,500 tuition
        // invoice for a 195,000 fee, paid in two halves).
        $belowPrice = $invoices->filter(fn ($i) => (float) $i->price > 0 && (float) $i->amount + 0.005 < (float) $i->price
            && $i->description !== \App\Modules\LegacyMigration\Support\FeeTypes::PLACEHOLDER)->values();
        // Old-portal invoices above their fee's price (2026-12-01): the import
        // made one invoice for several sessions paid in advance (e.g. 585,000
        // on a 195,000 fee). Corrected to the price, the rest shows as credit.
        $abovePrice = $invoices->filter(fn ($i) => (float) $i->price > 0 && (float) $i->amount > (float) $i->price + 0.005
            && str_starts_with((string) $i->invoice_number, 'LEG-'))->values();
        foreach ($abovePrice as $i) {
            $flag('INVOICE_ABOVE_PRICE', "{$i->fee} invoice is ".number_format((float) $i->amount, 2).', the fee is '.number_format((float) $i->price, 2).' (paid '.number_format((float) $i->amount_paid, 2).'): old-portal payment for several sessions; correct it to the fee and the rest is credit.',
                null, 'INVOICES');
        }
        foreach ($belowPrice as $i) {
            $flag('INVOICE_BELOW_PRICE', "{$i->fee} invoice is ".number_format((float) $i->amount, 2).', the fee is '.number_format((float) $i->price, 2).' (paid '.number_format((float) $i->amount_paid, 2).').',
                null, 'INVOICES');
        }

        // Old-portal prepaid credit (2026-12-01): a tuition invoice paid beyond
        // its amount by an old-portal top-up while a later one is unpaid.
        $tuitionBySession = $invoices->where('category', 'TUITION')->filter(fn ($i) => ! in_array($i->status, ['CANCELLED', 'WAIVED'], true))
            ->map(fn ($i) => ['i' => $i, 'start' => (string) ($this->sessionStart((int) $i->session_id) ?? '')])->sortBy('start')->values();
        foreach ($tuitionBySession as $k => $d) {
            $over = (float) $d['i']->amount_paid - (float) $d['i']->amount;
            if ($over > 0.005 && str_starts_with((string) $d['i']->invoice_number, 'LEG-')
                && $tuitionBySession->slice($k + 1)->contains(fn ($l) => (float) $l['i']->amount_paid + 0.005 < (float) $l['i']->amount && $l['start'] > $d['start'])) {
                $flag('CREDIT_TO_CARRY', "{$d['i']->fee} is paid ".number_format($over, 2).' beyond its amount (paid in advance on the old portal) while a later tuition invoice is unpaid.', null, 'CREDIT');
                break;
            }
        }

        $expectedNow = $entry !== null && $entryLevel !== null && $sessions !== [] && ! end($sessions)['gap']
            ? $this->levelAt($entryLevel, count($sessions) - 1, $duration) : null;
        if ($expectedNow !== null && (int) $s->current_level_id !== $expectedNow->id) {
            $flag('CURRENT_LEVEL', 'Current level is '.($s->currentLevel?->name ?? 'not set').", expected {$expectedNow->name} in {$upTo->name}.", $upTo->name, 'RECORDS');
        }

        return [
            'studentId' => $s->id,
            'name' => trim(($s->user?->first_name ?? '').' '.($s->user?->last_name ?? '')),
            'email' => $s->user?->email,
            'matricNumber' => $s->matric_number,
            'programName' => $s->program?->name,
            'status' => $s->status,
            'entryMode' => $s->entry_mode,
            'admissionSession' => $entry?->name,
            'entryLevel' => $entryLevel?->name,
            'currentLevel' => $s->currentLevel?->name,
            'expectedLevel' => $expectedNow?->name,
            'ready' => collect($flags)->where('blocking', true)->isEmpty(),
            'admittedLater' => $admittedLater,
            'invoicesAbovePrice' => $abovePrice->map(fn ($i) => ['invoiceId' => (int) $i->id, 'fee' => $i->fee, 'amount' => (float) $i->amount, 'price' => (float) $i->price, 'paid' => (float) $i->amount_paid])->all(),
            'invoicesBelowPrice' => $belowPrice->map(fn ($i) => ['invoiceId' => (int) $i->id, 'fee' => $i->fee, 'amount' => (float) $i->amount, 'price' => (float) $i->price, 'paid' => (float) $i->amount_paid])->all(),
            'flags' => $flags,
            'sessions' => $sessions,
        ];
    }

    /** Records for every session that isn't a gap, at the expected level; current level to the expected one. */
    private function setRecords(Student $s, array $row, AcademicSession $upTo, User $actor): array
    {
        $entryLevel = $this->level($this->entryLevelId($s));
        if ($entryLevel === null || $row['admissionSession'] === null) {
            return ['skipped' => 'No admission session or entry level.'];
        }
        $duration = (int) ($s->program?->duration_years ?? 0);
        $created = $fixed = 0;
        DB::transaction(function () use ($s, $row, $upTo, $entryLevel, $duration, &$created, &$fixed) {
            foreach ($row['sessions'] as $i => $sess) {
                if ($sess['gap']) {
                    continue;
                }
                $expected = $this->levelAt($entryLevel, $i, $duration);
                $next = $this->levelAt($entryLevel, $i + 1, $duration);
                $isLatest = $sess['id'] === $upTo->id;
                $existing = DB::table('student_session_standings')->where('student_id', $s->id)->where('academic_session_id', $sess['id'])->first();
                if ($existing === null) {
                    DB::table('student_session_standings')->insert([
                        'student_id' => $s->id, 'academic_session_id' => $sess['id'], 'program_id' => $s->program_id, 'level_id' => $expected->id,
                        'next_level_id' => $isLatest ? null : $next->id, 'registration_status' => $sess['registrations'] > 0 ? 'REGISTERED' : 'NOT_REGISTERED',
                        'outcome' => $isLatest ? 'PENDING' : 'PROMOTED', 'state' => $isLatest ? 'OPEN' : 'FINALIZED', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $created++;
                } elseif ((int) $existing->level_id !== $expected->id && $existing->state === 'OPEN') {
                    DB::table('student_session_standings')->where('id', $existing->id)->update(['level_id' => $expected->id, 'updated_at' => now()]);
                    $fixed++;
                }
            }
            if (! end($row['sessions'])['gap']) {
                $now = $this->levelAt($entryLevel, count($row['sessions']) - 1, $duration);
                DB::table('students')->where('id', $s->id)->update(['current_level_id' => $now->id, 'updated_at' => now()]);
            }
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'SET_SESSION_RECORDS', 'entityType' => 'Student', 'entityId' => $s->id,
            'oldValues' => ['current_level_id' => $s->current_level_id], 'newValues' => ['recordsCreated' => $created, 'levelsFixed' => $fixed, 'upTo' => $upTo->name]]);

        return ['recordsCreated' => $created, 'levelsFixed' => $fixed];
    }

    /**
     * Past sessions with no course registrations (2026-11-29): when neither
     * the old portal nor Moodle has the student's history, register them in
     * their programme's compulsory courses at the level they were at that
     * session, in the semester each course is taught, marked HISTORY (never
     * sent to Moodle), then add the session records. Electives are left out
     * (nobody knows which were taken). The session being checked is left
     * alone: students register for it themselves.
     */
    private function buildFromCurriculum(Student $s, array $row, AcademicSession $upTo, User $actor): array
    {
        $entryLevel = $this->level($this->entryLevelId($s));
        if ($entryLevel === null || $row['admissionSession'] === null) {
            return ['skipped' => 'No admission session or entry level.'];
        }
        $duration = (int) ($s->program?->duration_years ?? 0);
        $added = $sessionsBuilt = 0;
        $problems = [];
        DB::transaction(function () use ($s, $row, $upTo, $entryLevel, $duration, &$added, &$sessionsBuilt, &$problems) {
            foreach ($row['sessions'] as $i => $sess) {
                if ($sess['id'] === $upTo->id || $sess['registrations'] > 0) {
                    continue;
                }
                $level = $this->levelAt($entryLevel, $i, $duration);
                $courses = DB::table('program_courses as pc')->join('courses as c', 'c.id', '=', 'pc.course_id')
                    ->where('pc.program_id', $s->program_id)->where('pc.is_required', true)->where('c.level_id', $level->id)
                    ->whereNotNull('c.curriculum_semester')->get(['c.id', 'c.code', 'c.curriculum_semester']);
                if ($courses->isEmpty()) {
                    $problems[] = "{$sess['name']}: the programme has no compulsory {$level->name} courses with a semester set.";

                    continue;
                }
                $semesters = DB::table('semesters')->where('academic_session_id', $sess['id'])->orderBy('start_date')->orderBy('id')->get(['id', 'start_date', 'end_date'])->values();
                foreach ($courses as $c) {
                    $semester = $semesters->get((int) $c->curriculum_semester - 1);
                    if ($semester === null) {
                        $problems[] = "{$sess['name']}: no semester {$c->curriculum_semester} for {$c->code}.";

                        continue;
                    }
                    $offeringId = DB::table('course_offerings')->where('course_id', $c->id)->where('semester_id', $semester->id)->value('id')
                        ?? DB::table('course_offerings')->insertGetId(['course_id' => $c->id, 'academic_session_id' => $sess['id'], 'semester_id' => $semester->id,
                            'status' => \Illuminate\Support\Carbon::parse($semester->end_date)->isPast() ? 'CLOSED' : 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
                    $added += DB::table('student_enrollments')->insertOrIgnore(['student_id' => $s->id, 'offering_id' => $offeringId, 'semester_id' => $semester->id,
                        'status' => 'ENROLLED', 'source' => 'HISTORY', 'enrolled_at' => $semester->start_date, 'created_at' => now(), 'updated_at' => now()]);
                }
                $sessionsBuilt++;
            }
        });
        // The session records follow from the registrations now there.
        $fresh = $this->forStudents($upTo, Student::query()->whereKey($s->id)->get())[$s->id] ?? $row;
        $records = $this->setRecords($s, $fresh, $upTo, $actor);
        $this->audit->log(['userId' => $actor->id, 'action' => 'BUILD_HISTORY_FROM_CURRICULUM', 'entityType' => 'Student', 'entityId' => $s->id,
            'newValues' => ['sessions' => $sessionsBuilt, 'registrations' => $added, 'problems' => $problems]]);

        return ['sessionsBuilt' => $sessionsBuilt, 'registrationsAdded' => $added, 'problems' => $problems] + $records;
    }

    /**
     * Registrations from results (2026-11-29): every result in a session
     * before the one checked that has no course registration gets one, for
     * exactly that course and semester, marked HISTORY (never sent to
     * Moodle), with a CLOSED offering where none existed. Then the session
     * records. More exact than the curriculum: these are the courses the
     * student actually took and was graded in, electives included.
     */
    private function rebuildFromResults(Student $s, AcademicSession $upTo, User $actor): array
    {
        $results = DB::table('grades as g')->join('semesters as sm', 'sm.id', '=', 'g.semester_id')->join('academic_sessions as a', 'a.id', '=', 'sm.academic_session_id')
            ->where('g.student_id', $s->id)->where('a.start_date', '<', $upTo->start_date)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
                ->whereColumn('e.student_id', 'g.student_id')->whereColumn('o.course_id', 'g.course_id')->whereColumn('e.semester_id', 'g.semester_id')
                ->whereIn('e.status', ['ENROLLED', 'COMPLETED']))
            ->get(['g.course_id', 'g.semester_id', 'sm.start_date']);
        $added = $offerings = $skipped = 0;
        DB::transaction(function () use ($s, $results, &$added, &$offerings, &$skipped) {
            foreach ($results as $r) {
                [$offeringId, $created] = HistoryOfferings::ensure((int) $r->course_id, (int) $r->semester_id);
                $offerings += $created ? 1 : 0;
                $n = DB::table('student_enrollments')->insertOrIgnore(['student_id' => $s->id, 'offering_id' => $offeringId, 'semester_id' => $r->semester_id,
                    'status' => 'ENROLLED', 'source' => 'HISTORY', 'enrolled_at' => $r->start_date ?? now(), 'created_at' => now(), 'updated_at' => now()]);
                $n > 0 ? $added++ : $skipped++;
            }
        });
        $fresh = $this->forStudents($upTo, Student::query()->whereKey($s->id)->get())[$s->id] ?? null;
        $records = $fresh !== null ? $this->setRecords($s, $fresh, $upTo, $actor) : [];
        $this->audit->log(['userId' => $actor->id, 'action' => 'BUILD_HISTORY_FROM_RESULTS', 'entityType' => 'Student', 'entityId' => $s->id,
            'newValues' => ['registrations' => $added, 'offeringsCreated' => $offerings, 'skipped' => $skipped]]);

        return ['registrationsAdded' => $added, 'offeringsCreated' => $offerings]
            + ($skipped > 0 ? ['skipped' => "$skipped result(s) already have a dropped or withdrawn registration; left as they are."] : [])
            + $records;
    }

    /**
     * GPA and CGPA from the published results (2026-11-29): each semester's
     * GPA and the CGPA up to it (cgpa_history), each session's GPA and CGPA
     * on its session record, and the current CGPA. Credit-weighted grading
     * only; other schemes have no GPA.
     */
    private function recalculateGpa(Student $s, User $actor): array
    {
        $scheme = $s->program?->gradingScheme?->scheme_type ?? 'CREDIT_WEIGHTED_GPA';
        if ($scheme !== 'CREDIT_WEIGHTED_GPA') {
            return ['skipped' => "The programme is graded by $scheme, which has no GPA."];
        }
        $rows = DB::table('grades as g')->join('courses as c', 'c.id', '=', 'g.course_id')->join('semesters as sm', 'sm.id', '=', 'g.semester_id')
            ->join('academic_sessions as a', 'a.id', '=', 'sm.academic_session_id')
            ->where('g.student_id', $s->id)->where('g.status', 'PUBLISHED')->whereNotNull('g.grade_point')
            ->orderBy('a.start_date')->orderBy('sm.start_date')->orderBy('sm.id')
            ->get(['g.semester_id', 'sm.academic_session_id', 'g.grade_point', 'c.credit_units']);
        $old = $s->current_cgpa;
        $units = $points = 0.0;
        $semesters = $sessions = [];
        DB::transaction(function () use ($s, $rows, &$units, &$points, &$semesters, &$sessions) {
            foreach ($rows->groupBy('academic_session_id') as $sessionId => $sessionRows) {
                $sUnits = $sPoints = 0.0;
                foreach ($sessionRows->groupBy('semester_id') as $semesterId => $semRows) {
                    $u = (float) $semRows->sum(fn ($r) => (int) $r->credit_units);
                    $p = (float) $semRows->sum(fn ($r) => (float) $r->grade_point * (int) $r->credit_units);
                    $units += $u;
                    $points += $p;
                    $sUnits += $u;
                    $sPoints += $p;
                    $gpa = $u > 0 ? round($p / $u, 2) : 0.0;
                    $cgpa = $units > 0 ? round($points / $units, 2) : 0.0;
                    DB::table('cgpa_history')->updateOrInsert(['student_id' => $s->id, 'semester_id' => $semesterId],
                        ['gpa' => $gpa, 'cgpa' => $cgpa, 'total_credit_units' => (int) $u, 'created_at' => now()]);
                    $semesters[] = ['semesterId' => (int) $semesterId, 'gpa' => $gpa, 'cgpa' => $cgpa];
                }
                $sGpa = $sUnits > 0 ? round($sPoints / $sUnits, 2) : null;
                $sCgpa = $units > 0 ? round($points / $units, 2) : null;
                DB::table('student_session_standings')->where('student_id', $s->id)->where('academic_session_id', $sessionId)
                    ->update(['gpa' => $sGpa, 'cgpa' => $sCgpa, 'updated_at' => now()]);
                $sessions[] = ['sessionId' => (int) $sessionId, 'gpa' => $sGpa, 'cgpa' => $sCgpa];
            }
            DB::table('students')->where('id', $s->id)->update(['current_cgpa' => $units > 0 ? round($points / $units, 2) : null, 'updated_at' => now()]);
        });
        $cgpa = $units > 0 ? round($points / $units, 2) : null;
        $this->audit->log(['userId' => $actor->id, 'action' => 'RECALCULATE_GPA', 'entityType' => 'Student', 'entityId' => $s->id,
            'oldValues' => ['current_cgpa' => $old], 'newValues' => ['current_cgpa' => $cgpa, 'semesters' => count($semesters)]]);

        return ['cgpa' => $cgpa, 'creditUnits' => (int) $units, 'semesters' => count($semesters), 'sessions' => $sessions];
    }

    /** Invoices below their fee's price set to the price, status recalculated from what was paid. */
    private function correctInvoices(Student $s, array $row, User $actor): array
    {
        $fixed = 0;
        foreach (array_merge($row['invoicesBelowPrice'], $row['invoicesAbovePrice'] ?? []) as $i) {
            $inv = DB::table('invoices')->where('id', $i['invoiceId'])->first(['amount', 'amount_paid', 'status']);
            if ($inv === null) {
                continue;
            }
            $paid = (float) $inv->amount_paid;
            $status = $paid + 0.005 >= $i['price'] ? 'PAID' : ($paid > 0 ? 'PARTIALLY_PAID' : $inv->status);
            DB::table('invoices')->where('id', $i['invoiceId'])->update(['amount' => $i['price'], 'status' => $status, 'updated_at' => now()]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'CORRECT_INVOICE_AMOUNT', 'entityType' => 'Invoice', 'entityId' => $i['invoiceId'],
                'oldValues' => ['amount' => (float) $inv->amount, 'status' => $inv->status], 'newValues' => ['amount' => $i['price'], 'status' => $status, 'studentId' => $s->id]]);
            $fixed++;
        }

        return ['invoicesCorrected' => $fixed];
    }

    /** @var array<int, ?string> */
    private array $sessionStarts = [];

    private function sessionStart(int $id): ?string
    {
        return $this->sessionStarts[$id] ??= $id > 0 ? (string) DB::table('academic_sessions')->where('id', $id)->value('start_date') : null;
    }

    /**
     * Carry old-portal prepaid credit forward (2026-12-01): a tuition invoice
     * paid beyond its amount by an old-portal top-up (LEGACY-ADJ) passes the
     * excess to the student's later unpaid tuition invoices, oldest first.
     * Only top-ups move; real payments stay where they are.
     */
    private function carryCredit(Student $s, User $actor): array
    {
        $moves = [];
        DB::transaction(function () use ($s, &$moves) {
            $list = fn () => DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')
                ->leftJoin('academic_sessions as a', 'a.id', '=', DB::raw('coalesce(i.session_id, f.session_id)'))
                ->where('i.user_id', $s->user_id)->where('f.category', 'TUITION')->whereNotIn('i.status', ['CANCELLED', 'WAIVED'])
                ->orderBy('a.start_date')->orderBy('i.id')->lockForUpdate()
                ->get(['i.id', 'i.amount', 'i.amount_paid', 'a.id as session_id', 'a.name as session', 'a.start_date']);
            foreach ($list() as $donor) {
                $adjs = DB::table('payments')->where('invoice_id', $donor->id)->where('gateway', 'LEGACY')->where('status', 'COMPLETED')
                    ->where('reference_number', 'like', 'LEGACY-ADJ%')->orderByDesc('amount')->get(['id', 'amount']);
                foreach ($list() as $target) {
                    if ($target->start_date === null || $donor->start_date === null || $target->start_date <= $donor->start_date) {
                        continue;
                    }
                    $fresh = DB::table('invoices')->where('id', $donor->id)->first(['amount', 'amount_paid']);
                    $excess = (float) $fresh->amount_paid - (float) $fresh->amount;
                    $need = (float) $target->amount - (float) DB::table('invoices')->where('id', $target->id)->value('amount_paid');
                    foreach ($adjs as $adj) {
                        $left = (float) DB::table('payments')->where('id', $adj->id)->value('amount');
                        $take = round(min($excess, $need, $left), 2);
                        if ($take <= 0.005) {
                            continue;
                        }
                        $left - $take <= 0.005
                            ? DB::table('payments')->where('id', $adj->id)->delete()
                            : DB::table('payments')->where('id', $adj->id)->update(['amount' => round($left - $take, 2), 'updated_at' => now()]);
                        $ref = substr("LEGACY-ADJ-{$target->id}-CF{$adj->id}", 0, 45);
                        $n = DB::table('payments')->where('reference_number', 'like', "$ref%")->count();
                        DB::table('payments')->insert(['invoice_id' => $target->id, 'amount' => $take, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY',
                            'reference_number' => $n > 0 ? "$ref-$n" : $ref, 'status' => 'COMPLETED', 'paid_at' => now(), 'verified_at' => now(),
                            'verified_via' => 'LEGACY_IMPORT', 'session_id' => $target->session_id, 'session_source' => 'ADMIN']);
                        \App\Modules\Fee\Services\PaymentCheckService::recompute((int) $donor->id);
                        \App\Modules\Fee\Services\PaymentCheckService::recompute((int) $target->id);
                        $moves[] = ['from' => $donor->session, 'to' => $target->session, 'amount' => $take];
                        $excess -= $take;
                        $need -= $take;
                    }
                }
            }
        });
        if ($moves !== []) {
            $this->audit->log(['userId' => $actor->id, 'action' => 'CARRY_TUITION_CREDIT', 'entityType' => 'Student', 'entityId' => $s->id, 'newValues' => ['moves' => $moves]]);
        }

        return ['creditMoves' => $moves];
    }

    /** One grade pull per past semester where the chosen students have courses without a grade. */
    private function pullGrades(Collection $students, AcademicSession $upTo, User $actor): array
    {
        $ids = $students->pluck('id')->all();
        $missing = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
            ->leftJoin('grades as g', fn ($j) => $j->on('g.student_id', '=', 'e.student_id')->on('g.course_id', '=', 'o.course_id')->on('g.semester_id', '=', 'e.semester_id'))
            ->whereIn('e.student_id', $ids)->whereIn('e.status', ['ENROLLED', 'COMPLETED'])->whereNull('g.id')
            ->where('o.academic_session_id', '!=', $upTo->id)
            ->get(['e.semester_id', 'o.id as offering_id'])->groupBy('semester_id');
        $jobs = [];
        foreach ($missing as $semesterId => $rows) {
            try {
                $job = app(GradePullService::class)->start($actor, (int) $semesterId, null, $rows->pluck('offering_id')->unique()->map(fn ($v) => (int) $v)->values()->all());
                $jobs[] = ['semesterId' => (int) $semesterId, 'jobId' => $job->id, 'offerings' => $rows->pluck('offering_id')->unique()->count()];
            } catch (Throwable $e) {
                $jobs[] = ['semesterId' => (int) $semesterId, 'error' => $e->getMessage()];
            }
        }

        return ['gradePullJobs' => $jobs, 'done' => count($jobs)];
    }

    private function entryLevelId(Student $s): ?int
    {
        if ($s->entry_level_id !== null) {
            return (int) $s->entry_level_id;
        }

        return $s->entry_mode === 'DIRECT_ENTRY' ? $this->entryLevels->directEntryLevelId($s->program) : $this->entryLevels->baseLevelId($s->program);
    }

    /** $i sessions after entry, never above the programme's final level. */
    private function levelAt(Level $entry, int $i, int $durationYears): Level
    {
        $target = $entry->numeric_value + 100 * $i;
        if ($durationYears > 0) {
            $target = min($target, $durationYears * 100);
        }

        return $this->allLevels()->firstWhere('numeric_value', $target)
            ?? $this->allLevels()->filter(fn (Level $l) => $l->numeric_value <= $target)->last()
            ?? $entry;
    }

    private function level(?int $id): ?Level
    {
        return $id !== null ? $this->allLevels()->firstWhere('id', $id) : null;
    }

    /** @return Collection<int, Level> */
    private function allLevels(): Collection
    {
        return $this->levels ??= Level::query()->orderBy('numeric_value')->get();
    }
}
