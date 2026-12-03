<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\SessionTransition;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Session move-on repair (2026-11-28). The next session was switched on
 * without moving students on (and "Move on" then moved nobody, because they
 * had no record in the session they were leaving), so students stayed at
 * last session's level and registered last session's courses in the new
 * one. For a source → target pair this:
 *
 *  - works out each student's level in the source session: their record
 *    there if any, else their level before the target was first switched on
 *    (from the audit log: admins may have changed it since), else their
 *    current level;
 *  - moves them one level up (the same level at their programme's final
 *    level), like "Move on" does, provisionally: the promotion run confirms
 *    or corrects it once results are out;
 *  - drops their target-session registrations of courses at their
 *    source-session level (they are taking those in the source session,
 *    where lecturers are still grading). Courses below it (older
 *    carryovers) are kept. Only the portal registration is dropped: the
 *    Moodle enrolment stays (each course has one Moodle course for every
 *    session), so no grade is lost;
 *  - lists target-session invoices issued at the old level (changed by no
 *    one: the bursary decides).
 *
 * New entrants (admitted into the target session) are left alone.
 */
class SessionRepairService
{
    /** @var Collection<int, Level>|null */
    private ?Collection $levels = null;

    public function __construct(
        private readonly SourceStandingService $sourceStandings,
        private readonly AuditService $audit,
    ) {}

    /** When the target was first switched on (the audit log), else null. */
    public function defaultCutoff(AcademicSession $target): ?Carbon
    {
        $at = DB::table('audit_logs')->where('entity_type', 'AcademicSession')->where('entity_id', $target->id)
            ->where('new_values', 'like', '%"isActive":true%')->orderBy('created_at')->value('created_at');

        return $at !== null ? Carbon::parse($at) : null;
    }

    /** @return array<string, mixed> */
    public function preview(AcademicSession $source, AcademicSession $target, ?int $majorProgramId, ?Carbon $cutoff): array
    {
        $rows = $this->rows($source, $target, $majorProgramId, $cutoff);
        $toMove = $rows->where('action', 'MOVE');

        return [
            'source' => ['id' => $source->id, 'name' => $source->name],
            'target' => ['id' => $target->id, 'name' => $target->name],
            'cutoff' => $cutoff?->toISOString(),
            'summary' => [
                'students' => $rows->count(),
                'toMove' => $toMove->count(),
                'alreadyRight' => $rows->where('action', 'OK')->count(),
                'levelChangedAfterCutoff' => $rows->where('levelChangedAfterCutoff', true)->count(),
                'registrationsToDrop' => $rows->sum(fn ($r) => count($r['registrationsToDrop'])),
                'toMoveNotReady' => $toMove->where('recordsReady', false)->count(),
                'invoicesAtOldLevel' => $rows->sum(fn ($r) => count($r['invoicesAtOldLevel'])),
            ],
            'students' => $rows->values()->all(),
        ];
    }

    /**
     * Moves only students whose records are READY in the source session
     * (StudentRecordsCheckService), plus any an admin overrides.
     *
     * @param  list<int>  $overrideStudentIds
     * @return array<string, int>
     */
    public function apply(AcademicSession $source, AcademicSession $target, ?int $majorProgramId, ?Carbon $cutoff, User $actor, array $overrideStudentIds = []): array
    {
        $all = $this->rows($source, $target, $majorProgramId, $cutoff)->where('action', 'MOVE');
        $rows = $all->filter(fn ($r) => $r['recordsReady'] || in_array($r['studentId'], $overrideStudentIds, true));
        $out = ['moved' => 0, 'sourceRecordsCreated' => 0, 'registrationsDropped' => 0, 'dropFailures' => 0, 'leftPending' => $all->count() - $rows->count()];
        $enrollments = app(EnrollmentService::class);

        foreach ($rows as $row) {
            DB::transaction(function () use ($row, $source, $target, &$out) {
                $source_ = StudentSessionStanding::query()->where('student_id', $row['studentId'])->where('academic_session_id', $source->id)->first();
                if ($source_ === null) {
                    $source_ = StudentSessionStanding::query()->create([
                        'student_id' => $row['studentId'], 'academic_session_id' => $source->id, 'program_id' => $row['programId'],
                        'level_id' => $row['sourceLevel']['id'], 'registration_status' => 'REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
                    ]);
                    $out['sourceRecordsCreated']++;
                }
                $targetStanding = StudentSessionStanding::query()->where('student_id', $row['studentId'])->where('academic_session_id', $target->id)->first();
                if ($targetStanding === null) {
                    StudentSessionStanding::query()->create([
                        'student_id' => $row['studentId'], 'academic_session_id' => $target->id, 'program_id' => $row['programId'],
                        'level_id' => $row['correctLevel']['id'], 'registration_status' => 'NOT_REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
                        'is_provisional' => true, 'provisional_source_standing_id' => $source_->id,
                    ]);
                } elseif ($targetStanding->outcome === 'PENDING') {
                    $targetStanding->update(['level_id' => $row['correctLevel']['id']]);
                }
                Student::query()->whereKey($row['studentId'])->update(['current_level_id' => $row['correctLevel']['id']]);
                $out['moved']++;
            });

            foreach ($row['registrationsToDrop'] as $reg) {
                try {
                    $enrollments->drop(StudentEnrollment::query()->findOrFail($reg['enrollmentId']), "Session repair: {$reg['courseCode']} is a {$source->name} course for this student", $actor);
                    $out['registrationsDropped']++;
                } catch (Throwable $e) {
                    $out['dropFailures']++;
                    Log::warning('Session repair drop failed', ['enrollmentId' => $reg['enrollmentId'], 'error' => $e->getMessage()]);
                }
            }

            $this->audit->log(['userId' => $actor->id, 'action' => 'SESSION_REPAIR', 'entityType' => 'Student', 'entityId' => $row['studentId'],
                'oldValues' => ['levelNumber' => $row['currentLevel']['number'] ?? null],
                'newValues' => ['levelNumber' => $row['correctLevel']['number'], 'source' => $source->name, 'target' => $target->name,
                    'droppedRegistrations' => array_column($row['registrationsToDrop'], 'courseCode')]]);
        }

        // Moving on is now recorded, so "Move on" can be run again later.
        if (! SessionTransition::query()->where('source_session_id', $source->id)->where('target_session_id', $target->id)->exists()) {
            SessionTransition::query()->create(['major_program_id' => $majorProgramId, 'source_session_id' => $source->id, 'target_session_id' => $target->id,
                'provisional_count' => $out['moved'], 'skipped_count' => 0, 'created_by' => $actor->id]);
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'SESSION_REPAIR', 'entityType' => 'AcademicSession', 'entityId' => $target->id,
            'newValues' => $out + ['source' => $source->name, 'cutoff' => $cutoff?->toISOString()]]);

        return $out;
    }

    // ------------------------------------------------------------------

    /** @return Collection<int, array<string, mixed>> */
    private function rows(AcademicSession $source, AcademicSession $target, ?int $majorProgramId, ?Carbon $cutoff): Collection
    {
        $targetOfferingIds = DB::table('course_offerings')->where('academic_session_id', $target->id)->pluck('id');
        $rows = collect();

        Student::query()
            ->whereIn('status', SourceStandingService::ELIGIBLE_STATUSES)
            ->whereNotNull('current_level_id')
            ->when($majorProgramId !== null, fn ($q) => $q->whereHas('program', fn ($p) => $p->where('major_program_id', $majorProgramId)))
            ->with(['program.majorProgram', 'user', 'currentLevel'])
            ->chunkById(300, function ($students) use ($source, $target, $cutoff, $targetOfferingIds, &$rows) {
                $ids = $students->pluck('id');
                // Records check up to the source session (2026-11-28): only READY students move.
                $checks = app(\App\Modules\User\Services\StudentRecordsCheckService::class)->forStudents($source, $students);
                $sourceStandings = StudentSessionStanding::query()->where('academic_session_id', $source->id)->whereIn('student_id', $ids)->get()->keyBy('student_id');
                $targetStandings = StudentSessionStanding::query()->where('academic_session_id', $target->id)->whereIn('student_id', $ids)->get()->keyBy('student_id');

                foreach ($students as $s) {
                    if ($s->program?->majorProgram?->isSessionOnly() || $this->sourceStandings->isNewEntrantTo($s, $source, $target)) {
                        continue;
                    }
                    [$beforeCutoff, $changedAfter] = $this->levelBefore($s, $cutoff);
                    $sourceLevelId = $sourceStandings->get($s->id)?->level_id ?? $beforeCutoff ?? $s->current_level_id;
                    $sourceLevel = $this->level((int) $sourceLevelId);
                    if ($sourceLevel === null) {
                        continue;
                    }
                    $correct = $this->nextLevel($sourceLevel, (int) ($s->program?->duration_years ?? 0));
                    $targetStanding = $targetStandings->get($s->id);
                    $ok = (int) $s->current_level_id === $correct->id && $targetStanding !== null && (int) $targetStanding->level_id === $correct->id;

                    $drop = $ok || $correct->numeric_value === $sourceLevel->numeric_value ? collect() : StudentEnrollment::query()
                        ->where('student_id', $s->id)->where('status', 'ENROLLED')->whereIn('offering_id', $targetOfferingIds)
                        ->with('offering.course.level')->get()
                        ->filter(fn (StudentEnrollment $e) => ($n = $e->offering?->course?->level?->numeric_value) !== null
                            && $n >= $sourceLevel->numeric_value && $n < $correct->numeric_value);

                    $rows->push([
                        'studentId' => $s->id,
                        'programId' => $s->program_id,
                        'name' => trim(($s->user?->first_name ?? '').' '.($s->user?->last_name ?? '')),
                        'email' => $s->user?->email,
                        'matricNumber' => $s->matric_number,
                        'programName' => $s->program?->name,
                        'currentLevel' => $s->currentLevel !== null ? ['id' => $s->currentLevel->id, 'number' => $s->currentLevel->numeric_value, 'name' => $s->currentLevel->name] : null,
                        'sourceLevel' => ['id' => $sourceLevel->id, 'number' => $sourceLevel->numeric_value, 'name' => $sourceLevel->name],
                        'sourceLevelFrom' => $sourceStandings->has($s->id) ? 'RECORD' : ($beforeCutoff !== null ? 'BEFORE_SWITCH' : 'CURRENT'),
                        'correctLevel' => ['id' => $correct->id, 'number' => $correct->numeric_value, 'name' => $correct->name],
                        'levelChangedAfterCutoff' => $changedAfter,
                        'hasSourceRecord' => $sourceStandings->has($s->id),
                        'action' => $ok ? 'OK' : 'MOVE',
                        'registrationsToDrop' => $drop->map(fn (StudentEnrollment $e) => [
                            'enrollmentId' => $e->id, 'courseCode' => $e->offering?->course?->code, 'level' => $e->offering?->course?->level?->numeric_value,
                        ])->values()->all(),
                        'invoicesAtOldLevel' => $this->invoicesAtOldLevel($s, $correct, $cutoff),
                        'recordsReady' => $checks[$s->id]['ready'] ?? false,
                        'recordFlags' => array_values(array_unique(array_column(array_filter($checks[$s->id]['flags'] ?? [], fn ($f) => $f['blocking']), 'code'))),
                    ]);
                }
            });

        return $rows;
    }

    /**
     * The student's level before the cutoff, from the first level change
     * logged after it (placement, entry-term fix, conversion...).
     *
     * @return array{0: int|null, 1: bool} [level id before, changed after the cutoff]
     */
    private function levelBefore(Student $s, ?Carbon $cutoff): array
    {
        if ($cutoff === null) {
            return [null, false];
        }
        $logs = DB::table('audit_logs')->where('entity_type', 'Student')->where('entity_id', $s->id)
            ->where('created_at', '>=', $cutoff)->orderBy('created_at')->orderBy('id')->get(['old_values']);
        foreach ($logs as $log) {
            $old = json_decode((string) $log->old_values, true);
            if (! is_array($old)) {
                continue;
            }
            if (isset($old['current_level_id'])) {
                return [(int) $old['current_level_id'], true];
            }
            foreach (['levelNumber', 'level_number'] as $k) {
                if (isset($old[$k]) && is_numeric($old[$k])) {
                    $id = $this->allLevels()->firstWhere('numeric_value', (int) $old[$k])?->id;

                    return [$id, true];
                }
            }
        }

        return [null, false];
    }

    /** One level up; the same level at the programme's final level or the top level. */
    private function nextLevel(Level $from, int $durationYears): Level
    {
        if ($durationYears > 0 && $from->numeric_value >= $durationYears * 100) {
            return $from;
        }

        return $this->allLevels()->first(fn (Level $l) => $l->numeric_value > $from->numeric_value) ?? $from;
    }

    /** @return list<array<string, mixed>> */
    private function invoicesAtOldLevel(Student $s, Level $correct, ?Carbon $cutoff): array
    {
        return DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')->leftJoin('levels as l', 'l.id', '=', 'f.level_id')
            ->where('i.user_id', $s->user_id)->where('i.status', '!=', 'CANCELLED')
            ->whereNotNull('f.level_id')->where('f.level_id', '!=', $correct->id)->where('f.student_type', '!=', 'NEW')
            ->when($cutoff !== null, fn ($q) => $q->where('i.created_at', '>=', $cutoff))
            ->get(['i.id', 'i.invoice_number', 'f.name', 'l.name as level', 'i.amount', 'i.amount_paid', 'i.status'])
            ->map(fn ($i) => ['invoiceId' => $i->id, 'invoiceNumber' => $i->invoice_number, 'feeType' => $i->name, 'level' => $i->level,
                'amount' => (float) $i->amount, 'amountPaid' => (float) ($i->amount_paid ?? 0), 'status' => $i->status])
            ->all();
    }

    private function level(int $id): ?Level
    {
        return $this->allLevels()->firstWhere('id', $id);
    }

    /** @return Collection<int, Level> */
    private function allLevels(): Collection
    {
        return $this->levels ??= Level::query()->orderBy('numeric_value')->get();
    }
}
