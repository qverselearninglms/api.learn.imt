<?php

namespace App\Modules\User\Services;

use App\Modules\Audit\Services\AuditService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Students with missing programme details (2026-11-26). Many students brought
 * over from the old portal have no programme choice record (programme, entry
 * mode, study mode, session), or one with gaps, and some have no admission
 * session. Payments, the admission session and other screens read these, so
 * admins list such students and fill the gaps for many at once.
 */
class StudentProgrammeDetailsService
{
    public const ENTRY_MODES = ['UTME', 'DIRECT_ENTRY', 'TRANSFER'];

    public const STUDY_MODES = ['online', 'offline'];

    public const MISSING = ['choice', 'programme', 'entryMode', 'studyMode', 'session', 'admissionSession'];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  list<int>|null  $majorProgramIds  null = every major programme
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int, programs: list<array<string, mixed>>}
     */
    public function list(?string $search, ?string $missing, bool $onlyMissing, ?array $majorProgramIds, int $page, int $perPage): array
    {
        $q = $this->base($majorProgramIds);
        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $q->where(fn ($w) => $w->where('s.matric_number', 'like', $term)->orWhere('s.old_reg_number', 'like', $term)->orWhere('u.email', 'like', $term)
                ->orWhereRaw("CONCAT_WS(' ', u.first_name, u.last_name) LIKE ?", [$term])->orWhereRaw("CONCAT_WS(' ', u.last_name, u.first_name) LIKE ?", [$term]));
        }
        if ($missing !== null && in_array($missing, self::MISSING, true)) {
            $this->whereMissing($q, $missing);
        } elseif ($onlyMissing) {
            $q->where(function ($w) {
                foreach (self::MISSING as $m) {
                    $w->orWhere(fn ($x) => $this->whereMissing($x, $m));
                }
            });
        }

        $total = (clone $q)->count();
        $rows = $q->orderBy('u.last_name')->orderBy('u.first_name')->orderBy('s.id')->forPage($page, $perPage)->get([
            's.id as student_id', 's.user_id', 's.matric_number', 's.old_reg_number', 's.program_id', 's.entry_mode', 's.mode_of_study', 's.entry_session_id',
            'u.first_name', 'u.last_name', 'u.email', 'sp.name as student_program', 'es.name as entry_session',
            'c.id as choice_id', 'c.program_id as choice_program_id', 'cp.name as choice_program', 'c.entry_mode as choice_entry_mode',
            'c.study_mode as choice_study_mode', 'c.session_id as choice_session_id', 'cs.name as choice_session',
        ]);

        $programs = DB::table('programs')->when($majorProgramIds !== null, fn ($w) => $w->whereIn('major_program_id', $majorProgramIds))
            ->orderBy('name')->get(['id', 'name', 'code', 'major_program_id']);

        return [
            'rows' => $rows->map(fn ($r) => $this->row($r))->values()->all(),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'programs' => $programs->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name, 'code' => $p->code,
                'majorProgramId' => $p->major_program_id !== null ? (int) $p->major_program_id : null])->values()->all(),
        ];
    }

    /**
     * Fills the gaps for the chosen students. A value left out is taken from
     * what the student already has (their programme, entry mode, admission
     * session); with $overwrite false, values already set stay as they are.
     *
     * @param  list<int>  $studentIds
     * @param  array{programId?: int|null, entryMode?: string|null, studyMode?: string|null, sessionId?: int|null}  $values
     * @param  callable(?int): bool  $inScope
     * @return array{updated: int, unchanged: int, errors: list<array{studentId: int, name: string, error: string}>}
     */
    public function fill(array $studentIds, array $values, bool $overwrite, string $reason, int $actorId, callable $inScope): array
    {
        $students = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->join('programs as p', 'p.id', '=', 's.program_id')
            ->whereIn('s.id', $studentIds)->get(['s.id', 's.user_id', 's.program_id', 's.entry_mode', 's.entry_session_id', 'p.major_program_id', 'u.first_name', 'u.last_name'])
            ->keyBy('id');
        $updated = 0;
        $unchanged = 0;
        $errors = [];

        foreach ($studentIds as $id) {
            $s = $students->get($id);
            if ($s === null) {
                $errors[] = ['studentId' => $id, 'name' => '', 'error' => 'Student not found.'];

                continue;
            }
            $name = trim(($s->first_name ?? '').' '.($s->last_name ?? ''));
            if (! $inScope($s->major_program_id !== null ? (int) $s->major_program_id : null)) {
                $errors[] = ['studentId' => $id, 'name' => $name, 'error' => 'Outside your major programmes.'];

                continue;
            }
            try {
                $changed = DB::transaction(fn () => $this->fillOne($s, $values, $overwrite, $reason, $actorId, $inScope));
                $changed ? $updated++ : $unchanged++;
            } catch (HttpException $e) {
                $errors[] = ['studentId' => $id, 'name' => $name, 'error' => $e->getMessage()];
            }
        }

        return ['updated' => $updated, 'unchanged' => $unchanged, 'errors' => $errors];
    }

    private function fillOne(object $s, array $values, bool $overwrite, string $reason, int $actorId, callable $inScope): bool
    {
        $choice = DB::table('admission_program_choices')->where('user_id', $s->user_id)->orderByDesc('id')->lockForUpdate()->first();
        $pick = fn (string $key, $current, $fallback) => ($overwrite || $current === null || $current === '') && ($values[$key] ?? null) !== null
            ? $values[$key]
            : (($current === null || $current === '') ? $fallback : $current);

        $programId = (int) $pick('programId', $choice->program_id ?? null, $s->program_id);
        $entryMode = $pick('entryMode', $choice->entry_mode ?? null, $s->entry_mode);
        $studyMode = $pick('studyMode', $choice->study_mode ?? null, null);
        $sessionId = $pick('sessionId', $choice->session_id ?? null, $s->entry_session_id);

        $program = DB::table('programs')->where('id', $programId)->first(['id', 'major_program_id']);
        abort_if($program === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'That programme does not exist.');
        abort_unless($inScope($program->major_program_id !== null ? (int) $program->major_program_id : null), Response::HTTP_FORBIDDEN, 'That programme is outside your major programmes.');
        abort_if($studyMode === null || $studyMode === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick a study mode.');
        abort_if($sessionId === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick a session: the student has no admission session to use.');
        $session = DB::table('academic_sessions')->where('id', $sessionId)->first(['id', 'major_program_id']);
        abort_if($session === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'That session does not exist.');
        abort_if($session->major_program_id !== null && $program->major_program_id !== null && (int) $session->major_program_id !== (int) $program->major_program_id,
            Response::HTTP_UNPROCESSABLE_ENTITY, "That session belongs to another major programme than the student's programme.");

        $new = ['program_id' => $programId, 'entry_mode' => $entryMode, 'study_mode' => $studyMode, 'session_id' => (int) $sessionId,
            'major_program_id' => $program->major_program_id];
        $before = $choice !== null ? ['program_id' => $choice->program_id, 'entry_mode' => $choice->entry_mode, 'study_mode' => $choice->study_mode,
            'session_id' => $choice->session_id, 'major_program_id' => $choice->major_program_id] : null;

        $changes = [];
        if ($choice === null) {
            DB::table('admission_program_choices')->insert($new + ['user_id' => $s->user_id, 'created_at' => now(), 'updated_at' => now()]);
            $changes['choice'] = ['from' => null, 'to' => $new];
        } else {
            $diff = array_filter($new, fn ($v, $k) => (string) ($before[$k] ?? '') !== (string) ($v ?? ''), ARRAY_FILTER_USE_BOTH);
            if ($diff !== []) {
                if (isset($diff['session_id'])) {
                    $taken = DB::table('admission_program_choices')->where('user_id', $s->user_id)->where('session_id', $diff['session_id'])->where('id', '!=', $choice->id)->exists();
                    abort_if($taken, Response::HTTP_CONFLICT, 'The student already has a programme choice for that session.');
                }
                DB::table('admission_program_choices')->where('id', $choice->id)->update($diff + ['updated_at' => now()]);
                $changes['choice'] = ['from' => array_intersect_key($before, $diff), 'to' => $diff];
            }
        }

        if ($s->entry_session_id === null || ($overwrite && ($values['sessionId'] ?? null) !== null && (int) $s->entry_session_id !== (int) $sessionId)) {
            DB::table('students')->where('id', $s->id)->update(['entry_session_id' => (int) $sessionId, 'updated_at' => now()]);
            $changes['admissionSession'] = ['from' => $s->entry_session_id, 'to' => (int) $sessionId];
        }

        if ($changes === []) {
            return false;
        }
        $this->audit->log(['userId' => $actorId, 'action' => 'FILL_PROGRAMME_DETAILS', 'entityType' => 'Student', 'entityId' => $s->id,
            'newValues' => ['reason' => $reason, 'changes' => $changes]]);

        return true;
    }

    /** @param  list<int>|null  $majorProgramIds */
    private function base(?array $majorProgramIds): Builder
    {
        $latest = DB::table('admission_program_choices')->selectRaw('user_id, MAX(id) as id')->groupBy('user_id');

        return DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->join('programs as sp', 'sp.id', '=', 's.program_id')
            ->leftJoin('academic_sessions as es', 'es.id', '=', 's.entry_session_id')
            ->leftJoinSub($latest, 'lc', 'lc.user_id', '=', 's.user_id')
            ->leftJoin('admission_program_choices as c', 'c.id', '=', 'lc.id')
            ->leftJoin('programs as cp', 'cp.id', '=', 'c.program_id')
            ->leftJoin('academic_sessions as cs', 'cs.id', '=', 'c.session_id')
            ->when($majorProgramIds !== null, fn ($w) => $w->whereIn('sp.major_program_id', $majorProgramIds));
    }

    private function whereMissing(Builder $q, string $missing): void
    {
        match ($missing) {
            'choice' => $q->whereNull('c.id'),
            'programme' => $q->whereNull('c.program_id'),
            'entryMode' => $q->whereNull('c.entry_mode'),
            'studyMode' => $q->where(fn ($w) => $w->whereNull('c.study_mode')->orWhere('c.study_mode', '')),
            'session' => $q->whereNull('c.session_id'),
            'admissionSession' => $q->whereNull('s.entry_session_id'),
        };
    }

    /** @return array<string, mixed> */
    private function row(object $r): array
    {
        $missing = [];
        if ($r->choice_id === null) {
            $missing = ['choice', 'programme', 'entryMode', 'studyMode', 'session'];
        } else {
            $gaps = ['programme' => $r->choice_program_id, 'entryMode' => $r->choice_entry_mode, 'studyMode' => $r->choice_study_mode, 'session' => $r->choice_session_id];
            foreach ($gaps as $field => $value) {
                if ($value === null || $value === '') {
                    $missing[] = $field;
                }
            }
        }
        if ($r->entry_session_id === null) {
            $missing[] = 'admissionSession';
        }

        return [
            'studentId' => (int) $r->student_id,
            'userId' => (int) $r->user_id,
            'name' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
            'email' => $r->email,
            'matricNumber' => $r->matric_number,
            'oldRegNumber' => $r->old_reg_number,
            'student' => [
                'programId' => (int) $r->program_id,
                'programName' => $r->student_program,
                'entryMode' => $r->entry_mode,
                'modeOfStudy' => $r->mode_of_study,
                'admissionSessionId' => $r->entry_session_id !== null ? (int) $r->entry_session_id : null,
                'admissionSessionName' => $r->entry_session,
            ],
            'choice' => $r->choice_id === null ? null : [
                'id' => (int) $r->choice_id,
                'programId' => $r->choice_program_id !== null ? (int) $r->choice_program_id : null,
                'programName' => $r->choice_program,
                'entryMode' => $r->choice_entry_mode,
                'studyMode' => $r->choice_study_mode !== null ? Str::lower($r->choice_study_mode) : null,
                'sessionId' => $r->choice_session_id !== null ? (int) $r->choice_session_id : null,
                'sessionName' => $r->choice_session,
            ],
            'missing' => $missing,
        ];
    }
}
