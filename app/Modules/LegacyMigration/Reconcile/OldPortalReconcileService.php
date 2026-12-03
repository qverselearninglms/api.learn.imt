<?php

namespace App\Modules\LegacyMigration\Reconcile;

use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\User\Services\PaidApplicantConverter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Old portal reconciliation (2026-11-26). People who paid everything on the
 * old portal but had no reg number yet when the migration read it came
 * across as applicants. This compares four sources for each migrated person
 * and proposes a fix:
 *   - the old portal (admission status, reg number, admission session),
 *   - the portal's payments (Credo and old-portal credits) - the money,
 *   - Moodle (courses enrolled in, grades, last login) - where they are,
 *   - the portal itself (applicant or student, level, admission session).
 *
 * Verdicts: CONVERT (paid applicant -> student), PLACE (student whose
 * Moodle courses are at a higher level than the portal's), OK,
 * STAYS_APPLICANT (has not paid enough), NEEDS_ADMIN (the sources conflict).
 * Old reg numbers are filled in for everyone automatically.
 */
class OldPortalReconcileService
{
    public const VERDICTS = ['CONVERT', 'PLACE', 'NEEDS_ADMIN', 'STAYS_APPLICANT', 'OK'];

    public function __construct(
        private readonly OldPortalSource $oldPortal,
        private readonly MoodleEvidenceSource $moodle,
        private readonly PaidApplicantConverter $converter,
        private readonly AuditService $audit,
    ) {}

    /** @return array{people: list<array<string, mixed>>, summary: array<string, int>, moodleAvailable: bool, unmatched: int} */
    public function plan(): array
    {
        $old = $this->oldPortal->people();
        $userIds = $this->matchUsers($old);
        $matched = array_values(array_filter($old, fn ($r) => isset($userIds[$r['table'].':'.$r['id']])));
        $ids = array_values(array_unique(array_map(fn ($r) => $userIds[$r['table'].':'.$r['id']], $matched)));

        $users = User::query()->whereIn('id', $ids)->with('roles')->get()->keyBy('id');
        $students = DB::table('students as s')->leftJoin('levels as l', 'l.id', '=', 's.current_level_id')
            ->leftJoin('academic_sessions as es', 'es.id', '=', 's.entry_session_id')
            ->leftJoin('programs as p', 'p.id', '=', 's.program_id')
            ->whereIn('s.user_id', $ids)
            ->get(['s.id', 's.user_id', 's.matric_number', 's.old_reg_number', 'l.numeric_value as level', 'es.name as entry_session', 'p.major_program_id'])->keyBy('user_id');
        $paid = $this->payments($ids);
        $admissions = DB::table('admissions as a')->join('admission_applications as ap', 'ap.id', '=', 'a.application_id')
            ->whereIn('ap.user_id', $ids)->orderBy('a.id')->get(['ap.user_id', 'a.status', 'a.program_id'])->keyBy('user_id');
        $choices = DB::table('admission_program_choices as c')->leftJoin('programs as p', 'p.id', '=', 'c.program_id')
            ->whereIn('c.user_id', $ids)->orderBy('c.id')->get(['c.user_id', 'c.program_id', 'p.major_program_id'])->keyBy('user_id');

        $moodleAvailable = true;
        try {
            $evidence = $this->moodle->forUsers($users->mapWithKeys(fn ($u) => [$u->id => $u->email])->all());
        } catch (Throwable $e) {
            Log::warning('Old portal reconcile: Moodle unavailable', ['error' => $e->getMessage()]);
            $evidence = [];
            $moodleAvailable = false;
        }
        $courseMap = $this->moodleCourseMap($evidence);

        $people = [];
        foreach ($matched as $o) {
            $userId = $userIds[$o['table'].':'.$o['id']];
            $user = $users->get($userId);
            if ($user === null || isset($people[$userId])) {
                continue;
            }
            $student = $students->get($userId);
            $mp = $student?->major_program_id ?? $choices->get($userId)?->major_program_id;
            $people[$userId] = $this->assess($o, $user, $student, $paid[$userId] ?? [], $admissions->get($userId), $choices->get($userId),
                $this->moodleFor($evidence[$userId] ?? null, $courseMap), $mp);
        }
        $people = array_values($people);
        usort($people, fn ($a, $b) => array_search($a['verdict'], self::VERDICTS) <=> array_search($b['verdict'], self::VERDICTS) ?: strcmp($a['name'], $b['name']));

        $summary = array_fill_keys(self::VERDICTS, 0);
        foreach ($people as $p) {
            $summary[$p['verdict']]++;
        }
        $summary['oldRegToFill'] = count(array_filter($people, fn ($p) => $p['oldRegWillFill']));

        return ['people' => $people, 'summary' => $summary, 'moodleAvailable' => $moodleAvailable, 'unmatched' => count($old) - count($matched)];
    }

    /**
     * Apply the proposals for these people (CONVERT and PLACE only), with an
     * admin's overrides. Old reg numbers are filled for everyone first.
     *
     * @param  list<array{userId: int, levelNumber?: int|null, entrySessionId?: int|null}>  $items
     * @return array{converted: int, placed: int, oldRegFilled: int, errors: list<string>}
     */
    public function apply(array $items, User $actor): array
    {
        $plan = collect($this->plan()['people'])->keyBy('userId');
        $filled = $this->fillOldRegNumbers($plan->all(), $actor);
        $converted = $placed = 0;
        $errors = [];

        foreach ($items as $it) {
            $p = $plan->get((int) $it['userId']);
            if ($p === null) {
                $errors[] = "User #{$it['userId']} is not on the list.";

                continue;
            }
            $level = array_key_exists('levelNumber', $it) && $it['levelNumber'] !== null ? (int) $it['levelNumber'] : $p['proposal']['levelNumber'];
            $session = array_key_exists('entrySessionId', $it) && $it['entrySessionId'] !== null ? (int) $it['entrySessionId'] : $p['proposal']['entrySessionId'];
            try {
                if ($p['verdict'] === 'CONVERT') {
                    $this->convert($p, $level, $session, $actor);
                    $converted++;
                } elseif ($p['verdict'] === 'PLACE' || ($p['portal']['studentId'] !== null && (isset($it['levelNumber']) || isset($it['entrySessionId'])))) {
                    $this->place((int) $p['portal']['studentId'], $level, $session, $p, $actor);
                    $placed++;
                } else {
                    $errors[] = "{$p['name']}: nothing to apply ({$p['verdict']}).";
                }
            } catch (Throwable $e) {
                $errors[] = "{$p['name']}: ".$e->getMessage();
            }
        }

        return ['converted' => $converted, 'placed' => $placed, 'oldRegFilled' => $filled, 'errors' => $errors];
    }

    /** Fill in old reg numbers from the old portal where the portal has none (automatic). */
    public function fillOldRegNumbers(?array $people = null, ?User $actor = null): int
    {
        $people ??= $this->plan()['people'];
        $n = 0;
        foreach ($people as $p) {
            if (! $p['oldRegWillFill']) {
                continue;
            }
            $n += DB::table('students')->where('id', $p['portal']['studentId'])->whereNull('old_reg_number')
                ->update(['old_reg_number' => $p['oldPortal']['regNumber'], 'updated_at' => now()]);
        }
        if ($n > 0) {
            Log::info('Old reg numbers filled from the old portal', ['count' => $n, 'by' => $actor?->id]);
        }

        return $n;
    }

    // ---------------------------------------------------------------- assess

    /** @return array<string, mixed> */
    private function assess(array $o, User $user, ?object $student, array $paid, ?object $admission, ?object $choice, array $moodle, ?int $mp): array
    {
        $roles = $user->roles->pluck('name')->map(fn ($r) => Str::lower($r))->all();
        $isStudent = $student !== null;
        $reasons = [];
        $entry = $this->sessionByName($o['session'], $mp);
        $proposal = ['levelNumber' => null, 'entrySessionId' => $entry?->id, 'entrySessionName' => $entry?->name];

        $acceptance = (float) ($paid['ACCEPTANCE'] ?? 0);
        $tuition = (float) ($paid['TUITION'] ?? 0);
        $tuitionInvoice = (float) ($paid['tuitionInvoice'] ?? 0);
        $tuitionEnough = $tuition > 0 && ($tuitionInvoice <= 0 || $tuition + 0.01 >= $tuitionInvoice * 0.5);
        $oldSaysPaid = in_array($o['acceptance'], ['FULLY_PAID', 'PART_PAID'], true) && in_array($o['tuitionStatus'], ['FULLY_PAID', 'PART_PAID'], true);

        if (! $isStudent) {
            if ($acceptance > 0 && $tuitionEnough) {
                if ($o['admissionStatus'] === 'NOT_ADMITTED' || $o['denial'] !== null) {
                    $verdict = 'NEEDS_ADMIN';
                    $reasons[] = 'Paid acceptance and tuition, but the old portal says '.($o['denial'] ? "\"{$o['denial']}\"" : 'NOT ADMITTED').'.';
                } elseif ($admission === null && $choice === null) {
                    $verdict = 'NEEDS_ADMIN';
                    $reasons[] = 'Paid, but has no programme on the portal (no admission or programme choice).';
                } else {
                    $verdict = 'CONVERT';
                    $proposal['levelNumber'] = $moodle['level'] ?? 100;
                    $reasons[] = 'Paid acceptance (₦'.number_format($acceptance).') and tuition (₦'.number_format($tuition).') on the portal.';
                    if ($o['regNumber']) {
                        $reasons[] = "The old portal has given reg number {$o['regNumber']}.";
                    }
                    $reasons[] = $moodle['level'] !== null ? "Moodle courses are at {$moodle['level']} level." : 'No Moodle courses yet: 100 level.';
                }
            } elseif ($oldSaysPaid) {
                $verdict = 'NEEDS_ADMIN';
                $reasons[] = 'The old portal says acceptance and tuition are paid, but the portal has '.($acceptance > 0 ? '' : 'no acceptance payment').($acceptance <= 0 && ! $tuitionEnough ? ' and ' : '')
                    .($tuitionEnough ? '' : 'not enough tuition').'. Add the payment from Payment checks (Credo audit) first.';
            } else {
                $verdict = 'STAYS_APPLICANT';
                $reasons[] = $acceptance > 0 ? 'Acceptance paid; tuition not paid yet.' : 'Has not paid acceptance yet.';
            }
        } else {
            $level = $student->level !== null ? (int) $student->level : null;
            if ($moodle['level'] !== null && ($level === null || $moodle['level'] > $level)) {
                $verdict = 'PLACE';
                $proposal['levelNumber'] = $moodle['level'];
                $proposal['entrySessionId'] = null;
                $proposal['entrySessionName'] = null;
                $reasons[] = 'Moodle courses are at '.$moodle['level'].' level; the portal has '.($level !== null ? "$level level" : 'no level').'.';
            } else {
                $verdict = 'OK';
                $proposal['levelNumber'] = $level;
            }
        }

        return [
            'userId' => $user->id,
            'name' => trim($user->first_name.' '.$user->last_name),
            'email' => $user->email,
            'oldPortal' => ['table' => $o['table'], 'id' => $o['id']] + array_intersect_key($o, array_flip(['regNumber', 'admissionStatus', 'session', 'acceptance', 'tuitionStatus', 'tuitionAmountPaid', 'denial', 'status'])),
            'portal' => [
                'roles' => $roles,
                'studentId' => $student?->id !== null ? (int) $student->id : null,
                'matricNumber' => $student?->matric_number,
                'oldRegNumber' => $student?->old_reg_number,
                'level' => $student?->level !== null ? (int) $student->level : null,
                'entrySession' => $student?->entry_session,
                'admissionStatus' => $admission?->status,
                'hasProgrammeChoice' => $choice !== null,
            ],
            'payments' => ['application' => (float) ($paid['APPLICATION'] ?? 0), 'acceptance' => $acceptance, 'tuition' => $tuition, 'tuitionInvoice' => $tuitionInvoice],
            'moodle' => $moodle,
            'verdict' => $verdict,
            'reasons' => $reasons,
            'proposal' => $proposal,
            'oldRegWillFill' => $student !== null && $student->old_reg_number === null && $o['regNumber'] !== null,
        ];
    }

    // ----------------------------------------------------------------- apply

    private function convert(array $p, ?int $levelNumber, ?int $entrySessionId, User $actor): void
    {
        $this->converter->convert((int) $p['userId'], $levelNumber ?? 100, $entrySessionId, $p['oldPortal']['regNumber'] ?? null, $actor, 'OLD_PORTAL_RECONCILE', $p['reasons']);
    }

    private function place(int $studentId, ?int $levelNumber, ?int $entrySessionId, array $p, User $actor): void
    {
        $before = DB::table('students')->where('id', $studentId)->first(['current_level_id', 'entry_session_id']);
        $this->setPlacement($studentId, $levelNumber, $entrySessionId, $p['oldPortal']['regNumber'] ?? null);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $studentId,
            'oldValues' => (array) $before, 'newValues' => ['source' => 'OLD_PORTAL_RECONCILE', 'levelNumber' => $levelNumber, 'entrySessionId' => $entrySessionId, 'reasons' => $p['reasons']]]);
    }

    private function setPlacement(int $studentId, ?int $levelNumber, ?int $entrySessionId, ?string $oldReg): void
    {
        $update = ['updated_at' => now()];
        if ($levelNumber !== null) {
            $levelId = DB::table('levels')->where('numeric_value', $levelNumber)->value('id');
            abort_if($levelId === null, 422, "There is no $levelNumber level.");
            $update['current_level_id'] = $levelId;
        }
        if ($entrySessionId !== null) {
            abort_unless(DB::table('academic_sessions')->where('id', $entrySessionId)->exists(), 422, 'That session does not exist.');
            $update['entry_session_id'] = $entrySessionId;
        }
        DB::table('students')->where('id', $studentId)->update($update);
        if ($oldReg !== null) {
            DB::table('students')->where('id', $studentId)->whereNull('old_reg_number')->update(['old_reg_number' => $oldReg]);
        }
    }

    // --------------------------------------------------------------- helpers

    /** @return array<string, int> "table:id" => portal user id */
    private function matchUsers(array $old): array
    {
        $map = [];
        foreach (DB::table('legacy_id_map')->where('entity', 'user')->whereIn('legacy_table', ['application_payments', 'users'])->get(['legacy_table', 'legacy_id', 'new_id']) as $m) {
            $map[$m->legacy_table.':'.$m->legacy_id] = (int) $m->new_id;
        }
        $emails = array_values(array_filter(array_map(fn ($r) => $r['email'], $old)));
        $byEmail = [];
        foreach (array_chunk($emails, 500) as $chunk) {
            foreach (User::query()->whereIn(DB::raw('LOWER(email)'), $chunk)->get(['id', 'email']) as $u) {
                $byEmail[Str::lower((string) $u->email)] = (int) $u->id;
            }
        }
        foreach ($old as $r) {
            $key = $r['table'].':'.$r['id'];
            if (! isset($map[$key]) && $r['email'] !== null && isset($byEmail[$r['email']])) {
                $map[$key] = (int) $byEmail[$r['email']];
            }
        }

        return $map;
    }

    /** @return array<int, array<string, float>> completed payments per user and fee category, plus the largest tuition invoice */
    private function payments(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach (DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')->leftJoin('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->whereIn('i.user_id', $ids)->where('p.status', 'COMPLETED')->where('p.is_test_mode', false)
            ->groupBy('i.user_id', 'f.category')->get(['i.user_id', 'f.category', DB::raw('SUM(p.amount) as total')]) as $r) {
            $out[(int) $r->user_id][(string) $r->category] = (float) $r->total;
        }
        foreach (DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')->whereIn('i.user_id', $ids)
            ->where('f.category', 'TUITION')->where('i.status', '!=', 'CANCELLED')->groupBy('i.user_id')->get(['i.user_id', DB::raw('MAX(i.amount) as amount')]) as $r) {
            $out[(int) $r->user_id]['tuitionInvoice'] = (float) $r->amount;
        }

        return $out;
    }

    /** @return array<int, array{code: string, level: int|null, semester: int|null}> Moodle course id => the portal course it serves */
    private function moodleCourseMap(array $evidence): array
    {
        $ids = [];
        foreach ($evidence as $e) {
            foreach ($e['courses'] as $c) {
                $ids[$c['moodleCourseId']] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $map = [];
        foreach (DB::table('moodle_sync_courses as m')->join('course_offerings as o', 'o.id', '=', 'm.course_offering_id')
            ->join('courses as c', 'c.id', '=', 'o.course_id')->leftJoin('levels as l', 'l.id', '=', 'c.level_id')
            ->whereIn('m.moodle_course_id', array_keys($ids))
            ->get(['m.moodle_course_id', 'c.code', 'l.numeric_value', 'c.curriculum_semester']) as $r) {
            $map[(int) $r->moodle_course_id] ??= ['code' => $r->code, 'level' => $r->numeric_value !== null ? (int) $r->numeric_value : null, 'semester' => $r->curriculum_semester !== null ? (int) $r->curriculum_semester : null];
        }

        return $map;
    }

    /** @return array{account: bool, moodleUserId: int|null, lastAccess: string|null, level: int|null, courses: list<array<string, mixed>>} */
    private function moodleFor(?array $e, array $courseMap): array
    {
        if ($e === null) {
            return ['account' => false, 'moodleUserId' => null, 'lastAccess' => null, 'level' => null, 'courses' => []];
        }
        $courses = array_map(fn ($c) => $c + ['code' => $courseMap[$c['moodleCourseId']]['code'] ?? null, 'level' => $courseMap[$c['moodleCourseId']]['level'] ?? null,
            'semester' => $courseMap[$c['moodleCourseId']]['semester'] ?? null], $e['courses']);
        $levels = array_filter(array_map(fn ($c) => $c['level'], $courses));

        return ['account' => true, 'moodleUserId' => $e['moodleUserId'], 'lastAccess' => $e['lastAccess'], 'level' => $levels !== [] ? max($levels) : null, 'courses' => $courses];
    }

    private function sessionByName(?string $name, ?int $mp): ?object
    {
        if ($name === null) {
            return null;
        }
        $rows = DB::table('academic_sessions')->where('name', $name)
            ->when($mp !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $mp)->orWhereNull('major_program_id')))
            ->get(['id', 'name', 'major_program_id']);

        return $rows->firstWhere('major_program_id', $mp) ?? $rows->first();
    }
}
