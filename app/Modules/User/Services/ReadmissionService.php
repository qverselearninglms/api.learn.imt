<?php

namespace App\Modules\User\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use App\Models\User\StudentReadmission;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Admission\Services\EntryLevelResolver;
use App\Modules\Audit\Services\AuditService;
use App\Modules\User\Exceptions\UserException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Readmission and reinstatement (2026-12-03), the way a registry does it:
 *
 *  - a WITHDRAWN student is READMITTED, a SUSPENDED or RUSTICATED one is
 *    REINSTATED, a DEFERRED one RESUMES;
 *  - only on an approval (Senate, Academic Board, the Vice-Chancellor, the
 *    Registrar or a Dean), quoted by its reference and date;
 *  - into a named session, at the level they continue from (normally the
 *    level they stopped at, or the next one if they had been promoted);
 *  - recorded in a register, and reversible if entered by mistake.
 *
 * The student becomes ACTIVE at that level, gets an open standing for the
 * session (so registration and fees follow the normal rules), and their
 * login is switched back on if it had been switched off. Deleted accounts
 * (merged duplicates) are never offered.
 */
class ReadmissionService
{
    public const INACTIVE = ['WITHDRAWN', 'SUSPENDED', 'RUSTICATED', 'DEFERRED'];

    public const KINDS = ['WITHDRAWN' => 'READMISSION', 'SUSPENDED' => 'REINSTATEMENT', 'RUSTICATED' => 'REINSTATEMENT', 'DEFERRED' => 'RESUMPTION'];

    public const AUTHORITIES = ['SENATE', 'ACADEMIC_BOARD', 'VICE_CHANCELLOR', 'REGISTRAR', 'DEAN', 'OTHER'];

    public function __construct(
        private readonly ActiveTermResolver $terms,
        private readonly EntryLevelResolver $levels,
        private readonly AuditService $audit,
    ) {}

    /**
     * Students who can be brought back.
     *
     * @param  list<int>|null  $majorProgramIds  null = every major programme
     * @return list<array<string, mixed>>
     */
    public function candidates(?array $majorProgramIds, ?string $search, ?string $status): array
    {
        $query = Student::query()
            ->whereIn('status', $status !== null ? [$status] : self::INACTIVE)
            ->whereHas('user', fn ($u) => $u->whereNull('deleted_at'))
            ->with('user', 'program', 'currentLevel');
        if ($majorProgramIds !== null) {
            $query->whereHas('program', fn ($q) => $q->whereIn('major_program_id', $majorProgramIds ?: [0]));
        }
        if ($search !== null && trim($search) !== '') {
            $query->search($search);
        }

        return $query->orderBy('id')->limit(500)->get()->map(fn (Student $s) => $this->summary($s))->all();
    }

    /** One student, with the sessions and levels they can resume in and what is suggested. */
    public function options(Student $student): array
    {
        $student->loadMissing('user', 'program', 'currentLevel');
        $summary = $this->summary($student);
        $last = $this->lastStanding($student);
        $lastStart = $last?->academicSession?->start_date;

        $majorProgramId = $student->program?->major_program_id;
        $active = $this->terms->sessionForMajorProgram($majorProgramId);
        $sessions = AcademicSession::query()
            ->where(fn ($q) => $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'))
            ->when($lastStart !== null, fn ($q) => $q->where('start_date', '>=', $lastStart))
            ->orderBy('start_date')
            ->get()
            ->map(function (AcademicSession $s) use ($student) {
                $standing = StudentSessionStanding::query()->where('student_id', $student->id)->where('academic_session_id', $s->id)->first();

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'isActive' => (bool) $s->is_active,
                    'startDate' => $s->start_date?->toDateString(),
                    // A session whose result for this student is already final can't be resumed in.
                    'available' => $standing?->state !== 'FINALIZED',
                ];
            })->values();

        // A deferred student resumes in the year their deferment was approved for (2026-12-03).
        $deferredTo = $student->status === 'DEFERRED'
            ? app(DefermentService::class)->approvedFor($student)
            : null;
        $deferredSession = $deferredTo !== null
            ? ($deferredTo->target_session_id ?? AcademicSession::query()->where('name', $deferredTo->target_year)
                ->where(fn ($q) => $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'))->value('id'))
            : null;

        return $summary + [
            'deferredToYear' => $deferredTo?->target_year,
            'sessions' => $sessions->all(),
            'levels' => $this->levelChoices($student),
            'suggestedSessionId' => $sessions->firstWhere('id', $deferredSession)['id'] ?? $sessions->firstWhere('id', $active?->id)['id'] ?? $sessions->firstWhere('available', true)['id'] ?? null,
            'authorities' => self::AUTHORITIES,
            'history' => StudentReadmission::query()->where('student_id', $student->id)->latest('id')->get()->map(fn ($r) => $this->entry($r))->all(),
        ];
    }

    /**
     * Bring the student back.
     *
     * @param  array{resumeSessionId: int, levelNumber?: ?int, approvalAuthority: string, approvalReference: string, approvalDate: string, reason: string, conditions?: ?string}  $data
     */
    public function readmit(Student $student, array $data, User $actor): StudentReadmission
    {
        $student->loadMissing('program', 'user');
        if (! in_array($student->status, self::INACTIVE, true)) {
            throw UserException::make('NOT_INACTIVE', "This student is {$student->status}; only withdrawn, suspended, rusticated or deferred students can be brought back.", 422);
        }
        if ($student->user === null || $student->user->deleted_at !== null) {
            throw UserException::make('ACCOUNT_DELETED', "This student's login was deleted (a merged or removed account), so they can't be brought back here.", 422);
        }

        $session = AcademicSession::query()->find($data['resumeSessionId']);
        $majorProgramId = $student->program?->major_program_id;
        if ($session === null || ($session->major_program_id !== null && $majorProgramId !== null && (int) $session->major_program_id !== (int) $majorProgramId)) {
            throw UserException::make('SESSION_NOT_ALLOWED', "That session is not one of this student's programme's sessions.", 422);
        }
        $existing = StudentSessionStanding::query()->where('student_id', $student->id)->where('academic_session_id', $session->id)->first();
        if ($existing?->state === 'FINALIZED') {
            throw UserException::make('SESSION_FINALIZED', "This student's {$session->name} result is already final. Choose a later session.", 422);
        }

        $levelId = null;
        if (EntryLevelResolver::usesLevels($student->program)) {
            $choice = collect($this->levelChoices($student))->firstWhere('levelNumber', (int) ($data['levelNumber'] ?? 0));
            if ($choice === null) {
                throw UserException::make('LEVEL_NOT_ALLOWED', 'Choose one of the levels offered for this programme.', 422);
            }
            $levelId = $choice['id'];
        }

        return DB::transaction(function () use ($student, $data, $actor, $session, $existing, $levelId) {
            $fromStatus = $student->status;
            $previousLevelId = $student->current_level_id;

            $previousStanding = null;
            $created = false;
            if ($existing !== null) {
                $previousStanding = $existing->only(['level_id', 'registration_status', 'outcome', 'state', 'program_id']);
                $existing->update([
                    'level_id' => $levelId ?? $existing->level_id,
                    'program_id' => $student->program_id,
                    'registration_status' => $existing->registration_status === 'REGISTERED' ? 'REGISTERED' : 'NOT_REGISTERED',
                    'outcome' => 'PENDING',
                    'state' => 'OPEN',
                ]);
                $standing = $existing;
            } else {
                $standing = StudentSessionStanding::query()->create([
                    'student_id' => $student->id, 'academic_session_id' => $session->id, 'program_id' => $student->program_id,
                    'level_id' => $levelId ?? $student->current_level_id, 'registration_status' => 'NOT_REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
                ]);
                $created = true;
            }

            DB::table('students')->where('id', $student->id)->update(array_filter([
                'status' => 'ACTIVE',
                'current_level_id' => $levelId,
            ], fn ($v) => $v !== null) + ['updated_at' => now()]);

            $reactivated = ! (bool) $student->user->is_active;
            if ($reactivated) {
                DB::table('users')->where('id', $student->user_id)->update(['is_active' => true, 'updated_at' => now()]);
            }

            $record = StudentReadmission::query()->create([
                'student_id' => $student->id,
                'kind' => self::KINDS[$fromStatus],
                'from_status' => $fromStatus,
                'resume_session_id' => $session->id,
                'resume_level_id' => $levelId,
                'previous_level_id' => $previousLevelId,
                'approval_authority' => $data['approvalAuthority'],
                'approval_reference' => trim($data['approvalReference']),
                'approval_date' => $data['approvalDate'],
                'reason' => trim($data['reason']),
                'conditions' => isset($data['conditions']) && trim((string) $data['conditions']) !== '' ? trim($data['conditions']) : null,
                'standing_id' => $standing->id,
                'standing_created' => $created,
                'previous_standing' => $previousStanding,
                'reactivated_login' => $reactivated,
                'processed_by' => $actor->id,
            ]);

            $this->audit->log([
                'userId' => $actor->id, 'action' => 'READMIT', 'entityType' => 'Student', 'entityId' => $student->id,
                'oldValues' => ['status' => $fromStatus, 'current_level_id' => $previousLevelId],
                'newValues' => ['status' => 'ACTIVE', 'current_level_id' => $levelId ?? $previousLevelId, 'readmissionId' => $record->id,
                    'kind' => $record->kind, 'session' => $session->name, 'approval' => "{$record->approval_authority} {$record->approval_reference}", 'reason' => $record->reason],
            ]);

            return $record;
        });
    }

    /** Undo a readmission entered by mistake, before the student has registered courses in that session. */
    public function reverse(StudentReadmission $record, string $reason, User $actor): StudentReadmission
    {
        if ($record->reversed_at !== null) {
            throw UserException::make('ALREADY_REVERSED', 'This readmission has already been reversed.', 422);
        }
        $later = StudentReadmission::query()->where('student_id', $record->student_id)->where('id', '>', $record->id)->whereNull('reversed_at')->exists();
        if ($later) {
            throw UserException::make('NOT_LATEST', 'A later readmission exists for this student; reverse that one first.', 422);
        }
        $student = Student::query()->findOrFail($record->student_id);
        if ($student->status !== 'ACTIVE') {
            throw UserException::make('STATUS_CHANGED', "This student is now {$student->status}; their status changed after the readmission, so it can't be reversed.", 422);
        }
        $registered = DB::table('student_enrollments')
            ->where('student_id', $student->id)
            ->where('status', 'ENROLLED')
            ->whereIn('semester_id', DB::table('semesters')->where('academic_session_id', $record->resume_session_id)->select('id'))
            ->exists();
        if ($registered) {
            throw UserException::make('HAS_REGISTRATIONS', 'This student has registered courses in the session they were readmitted into. Drop those first.', 422);
        }

        return DB::transaction(function () use ($record, $reason, $actor, $student) {
            DB::table('students')->where('id', $student->id)->update(['status' => $record->from_status, 'current_level_id' => $record->previous_level_id, 'updated_at' => now()]);

            $standing = $record->standing_id !== null ? StudentSessionStanding::query()->find($record->standing_id) : null;
            if ($standing !== null) {
                if ($record->standing_created) {
                    $standing->delete();
                } elseif (is_array($record->previous_standing)) {
                    $standing->update($record->previous_standing);
                }
            }
            if ($record->reactivated_login) {
                DB::table('users')->where('id', $student->user_id)->update(['is_active' => false, 'updated_at' => now()]);
            }

            $record->update(['reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => trim($reason)]);
            $this->audit->log([
                'userId' => $actor->id, 'action' => 'READMIT_REVERSED', 'entityType' => 'Student', 'entityId' => $student->id,
                'oldValues' => ['status' => 'ACTIVE'], 'newValues' => ['status' => $record->from_status, 'readmissionId' => $record->id, 'reason' => trim($reason)],
            ]);

            return $record->refresh();
        });
    }

    /**
     * The register: every readmission, newest first.
     *
     * @param  list<int>|null  $majorProgramIds
     * @return list<array<string, mixed>>
     */
    public function register(?array $majorProgramIds, ?string $search): array
    {
        return StudentReadmission::query()
            ->whereHas('student', function ($q) use ($majorProgramIds, $search) {
                if ($majorProgramIds !== null) {
                    $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $majorProgramIds ?: [0]));
                }
                if ($search !== null && trim($search) !== '') {
                    $q->search($search);
                }
            })
            ->with('student.user', 'student.program', 'resumeSession', 'resumeLevel', 'previousLevel', 'processedBy', 'reversedBy')
            ->latest('id')->limit(500)->get()
            ->map(fn ($r) => $this->entry($r))->all();
    }

    /** @return array<string, mixed> */
    public function entry(StudentReadmission $r): array
    {
        $r->loadMissing('student.user', 'student.program', 'resumeSession', 'resumeLevel', 'previousLevel', 'processedBy', 'reversedBy');
        $name = fn (?User $u) => $u !== null ? trim($u->first_name.' '.$u->last_name) : null;

        return [
            'id' => $r->id,
            'studentId' => $r->student_id,
            'name' => $name($r->student?->user),
            'matricNumber' => $r->student?->matric_number,
            'programName' => $r->student?->program?->name,
            'kind' => $r->kind,
            'fromStatus' => $r->from_status,
            'resumeSession' => $r->resumeSession ? ['id' => $r->resumeSession->id, 'name' => $r->resumeSession->name] : null,
            'resumeLevel' => $r->resumeLevel ? ['id' => $r->resumeLevel->id, 'name' => $r->resumeLevel->name, 'levelNumber' => (int) $r->resumeLevel->numeric_value] : null,
            'previousLevel' => $r->previousLevel ? ['id' => $r->previousLevel->id, 'name' => $r->previousLevel->name, 'levelNumber' => (int) $r->previousLevel->numeric_value] : null,
            'approvalAuthority' => $r->approval_authority,
            'approvalReference' => $r->approval_reference,
            'approvalDate' => $r->approval_date?->toDateString(),
            'reason' => $r->reason,
            'conditions' => $r->conditions,
            'processedBy' => $name($r->processedBy),
            'processedAt' => $r->created_at?->toIso8601String(),
            'reversedAt' => $r->reversed_at?->toIso8601String(),
            'reversedBy' => $name($r->reversedBy),
            'reversalReason' => $r->reversal_reason,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function summary(Student $s): array
    {
        $s->loadMissing('user', 'program', 'currentLevel');
        $last = $this->lastStanding($s);
        $left = $this->leftRecord($s);
        $suggested = $this->suggestedLevel($s, $last);

        return [
            'studentId' => $s->id,
            'name' => trim(($s->user?->first_name ?? '').' '.($s->user?->last_name ?? '')),
            'email' => $s->user?->email,
            'matricNumber' => $s->matric_number,
            'programName' => $s->program?->name,
            'majorProgramId' => $s->program?->major_program_id !== null ? (int) $s->program->major_program_id : null,
            'status' => $s->status,
            'kind' => self::KINDS[$s->status] ?? null,
            'loginActive' => (bool) ($s->user?->is_active ?? false),
            'currentLevel' => $this->levelRef($s->currentLevel),
            'usesLevels' => EntryLevelResolver::usesLevels($s->program),
            'statusSince' => $left['at'],
            'statusReason' => $left['reason'],
            'lastSession' => $last !== null ? [
                'id' => $last->academic_session_id,
                'name' => $last->academicSession?->name,
                'level' => $this->levelRef($last->level),
                'outcome' => $last->outcome,
                'state' => $last->state,
                'cgpa' => $last->cgpa !== null ? (string) $last->cgpa : null,
            ] : null,
            'outstandingFees' => (float) DB::table('invoices')->where('student_id', $s->id)
                ->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])
                ->sum(DB::raw('amount - COALESCE(amount_paid, 0)')),
            'suggestedLevel' => $this->levelRef($suggested),
        ];
    }

    private function lastStanding(Student $s): ?StudentSessionStanding
    {
        return StudentSessionStanding::query()
            ->where('student_id', $s->id)
            ->where('state', '!=', 'VOIDED')
            ->with('academicSession', 'level', 'nextLevel')
            ->get()
            ->sortBy(fn ($st) => [$st->academicSession?->start_date?->timestamp ?? 0, $st->id])
            ->last();
    }

    /**
     * Where they continue from: the level of their last session, or the next
     * level when that session ended in a promotion.
     */
    private function suggestedLevel(Student $s, ?StudentSessionStanding $last): ?Level
    {
        if (! EntryLevelResolver::usesLevels($s->program)) {
            return null;
        }
        if ($last !== null) {
            if ($last->state === 'FINALIZED' && str_starts_with((string) $last->outcome, 'PROMOTED') && $last->nextLevel !== null) {
                return $last->nextLevel;
            }
            if ($last->level !== null) {
                return $last->level;
            }
        }

        return $s->currentLevel;
    }

    /** @return list<array{id: int, name: string, levelNumber: int}> levels from their entry level to the programme's final level */
    private function levelChoices(Student $s): array
    {
        if (! EntryLevelResolver::usesLevels($s->program)) {
            return [];
        }
        $entry = $this->levels->levelNumber($this->levels->studentEntryLevelId($s)) ?? 100;
        $duration = (int) ($s->program?->duration_years ?? 0);
        $final = $duration > 0 ? max($duration * 100, $entry) : 900;

        // Only the regular levels (100, 200, ...): special ones like "GS Graduates" (302) are left out (2026-12-03).
        return Level::query()->whereBetween('numeric_value', [$entry, $final])->whereRaw('numeric_value % 100 = 0')->orderBy('numeric_value')->get()
            ->map(fn (Level $l) => ['id' => $l->id, 'name' => $l->name, 'levelNumber' => (int) $l->numeric_value])->values()->all();
    }

    /** When and why the student's current status was set, from the audit log. @return array{at: ?string, reason: ?string} */
    private function leftRecord(Student $s): array
    {
        $row = DB::table('audit_logs')
            ->where('entity_type', 'Student')->where('entity_id', $s->id)
            ->where('new_values', 'like', '%"status":"'.$s->status.'"%')
            ->orderByDesc('id')->first(['created_at', 'new_values']);
        if ($row === null) {
            return ['at' => $s->updated_at?->toIso8601String(), 'reason' => null];
        }
        $values = json_decode((string) $row->new_values, true) ?: [];

        return ['at' => Carbon::parse($row->created_at)->toIso8601String(), 'reason' => $values['reason'] ?? null];
    }

    /** @return array{id: int, name: string, levelNumber: int}|null */
    private function levelRef(?Level $l): ?array
    {
        return $l !== null ? ['id' => $l->id, 'name' => $l->name, 'levelNumber' => (int) $l->numeric_value] : null;
    }
}
