<?php

namespace App\Modules\Enrollment\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\Semester;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Enrollment\Exceptions\EnrollmentException;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * New students' entry term (2026-11-24). A new student starts in the session
 * they were admitted into, first semester, at their admission level
 * (ActiveTermResolver::studentTerm()). Before that fix they were shown the
 * running session's term, so some registered for the wrong courses.
 *
 * This finds those students and lets an admin drop the wrong registrations
 * and correct the level, so the students see the right courses and register
 * themselves. Used by the admin screen and by
 * `php artisan students:entry-term-registrations`.
 *
 * A student counts as new when their admission session is not earlier than
 * their major program's active session. A registration is wrong when it is
 * still ENROLLED in a semester outside the admission session.
 */
class EntryTermService
{
    public const ISSUE_WRONG_TERM = 'WRONG_TERM_REGISTRATIONS';

    public const ISSUE_LEVEL = 'LEVEL_MISMATCH';

    /** Students who have left (2026-12-02): never listed or fixed here. */
    private const LEFT = ['WITHDRAWN', 'GRADUATED'];

    /** @var array<string, AcademicSession|null> active session per major program */
    private array $activeByMajorProgram = [];

    public function __construct(
        private readonly ActiveTermResolver $terms,
        private readonly AuditService $audit,
        private readonly MoodleSyncService $moodleSync,
    ) {}

    /**
     * Every new student with something to fix.
     *
     * @param  list<int>|null  $majorProgramIds  null = every major program
     * @return list<array<string, mixed>>
     */
    public function scan(?array $majorProgramIds = null, ?string $search = null): array
    {
        $out = [];
        // A search is a look-up (2026-11-25): every matching student is
        // listed, with nothing to fix or with why they don't count as new,
        // so an admin can see which term any student gets and why.
        $lookup = $search !== null && trim($search) !== '';
        $query = Student::query()->when(! $lookup, fn ($q) => $q->where(fn ($w) => $w->whereNotNull('admission_id')->orWhereNotNull('entry_session_id')
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('admissions as a')->join('admission_applications as ap', 'ap.id', '=', 'a.application_id')->whereColumn('ap.user_id', 'students.user_id'))))
            ->when(! $lookup, fn ($q) => $q->whereNotIn('status', self::LEFT))
            ->with('program', 'user', 'currentLevel', 'admission');
        if ($majorProgramIds !== null) {
            $query->whereHas('program', fn ($q) => $q->whereIn('major_program_id', $majorProgramIds ?: [0]));
        }
        if ($lookup) {
            $query->search($search);
        }

        $query->chunkById(500, function (Collection $students) use (&$out, $lookup) {
            foreach ($students as $student) {
                $row = $lookup ? $this->lookup($student) : $this->describe($student);
                if ($row !== null && ($lookup || $row['issues'] !== [])) {
                    $out[] = $row;
                }
            }
        });

        return $out;
    }

    /**
     * One student's entry term, wrong registrations and level, whether or
     * not anything needs fixing. Null when the student isn't new (or has no
     * admission record): their active term is already right.
     *
     * @return array<string, mixed>|null
     */
    public function describe(Student $student): ?array
    {
        if (in_array($student->status, self::LEFT, true)) {
            return null;
        }
        $student->loadMissing('program', 'user', 'currentLevel', 'admission');
        $entry = $this->terms->entrySession($student);
        if ($entry === null || ! $this->isNew($student, $entry)) {
            return null;
        }

        $term = $this->terms->studentTerm($student);
        $expectedLevel = $this->expectedLevel($student);
        $wrong = $this->wrongRegistrations($student, $entry);

        $issues = [];
        if ($wrong->isNotEmpty()) {
            $issues[] = self::ISSUE_WRONG_TERM;
        }
        if ($expectedLevel !== null && (int) $student->current_level_id !== $expectedLevel->id) {
            $issues[] = self::ISSUE_LEVEL;
        }

        return [
            'studentId' => $student->id,
            'matricNumber' => $student->matric_number,
            'name' => trim(($student->user?->first_name ?? '').' '.($student->user?->last_name ?? '')),
            'email' => $student->user?->email,
            'programName' => $student->program?->name,
            'majorProgramId' => $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null,
            'admittedInto' => ['id' => $entry->id, 'name' => $entry->name],
            'admittedIntoSource' => $this->terms->entrySessionSource($student)['source'],
            'currentLevel' => $this->level($student->currentLevel),
            'expectedLevel' => $this->level($expectedLevel),
            'term' => [
                'session' => $term['session'] !== null ? ['id' => $term['session']->id, 'name' => $term['session']->name] : null,
                'semester' => $term['semester'] !== null ? ['id' => $term['semester']->id, 'name' => $term['semester']->name] : null,
            ],
            'wrongRegistrations' => $wrong->map(fn (StudentEnrollment $e) => $this->registration($e))->values()->all(),
            'issues' => $issues,
            'isNew' => true,
            'note' => null,
        ];
    }

    /**
     * Any student, new or not (a search): describe() for a new student,
     * otherwise the term they follow and why they don't count as new.
     *
     * @return array<string, mixed>
     */
    public function lookup(Student $student): array
    {
        $row = $this->describe($student);
        if ($row !== null) {
            return $row;
        }

        $student->loadMissing('program', 'user', 'currentLevel', 'admission');
        $entry = $this->terms->entrySession($student);
        $term = $this->terms->studentTerm($student);
        $active = $term['session'];

        $source = $this->terms->entrySessionSource($student);
        $note = match (true) {
            in_array($student->status, self::LEFT, true) => 'This student has '.($student->status === 'GRADUATED' ? 'graduated' : 'withdrawn').', so they are left out of this check.',
            $source['admissionId'] === null && $entry === null => 'No admission record is found for this student, so the session they were admitted into is unknown. They follow the active term. Set the session they were admitted into below.',
            $entry === null => 'Their admission record has no session, so the session they were admitted into is unknown. They follow the active term. Set the session they were admitted into below.',
            default => "Admitted into {$entry->name}, before the active session".($active !== null ? " {$active->name}" : '').': a returning student, who follows the active term.',
        };

        return [
            'studentId' => $student->id,
            'matricNumber' => $student->matric_number,
            'name' => trim(($student->user?->first_name ?? '').' '.($student->user?->last_name ?? '')),
            'email' => $student->user?->email,
            'programName' => $student->program?->name,
            'majorProgramId' => $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null,
            'admittedInto' => $entry !== null ? ['id' => $entry->id, 'name' => $entry->name] : null,
            'admittedIntoSource' => $source['source'],
            'currentLevel' => $this->level($student->currentLevel),
            'expectedLevel' => $this->level($this->expectedLevel($student)),
            'term' => [
                'session' => $active !== null ? ['id' => $active->id, 'name' => $active->name] : null,
                'semester' => $term['semester'] !== null ? ['id' => $term['semester']->id, 'name' => $term['semester']->name] : null,
            ],
            'wrongRegistrations' => [],
            'issues' => [],
            'isNew' => false,
            'note' => $note,
        ];
    }

    /**
     * Drop a new student's registrations outside their admission session
     * (all of them, or only $enrollmentIds). Always DROPPED, never WITHDRAWN:
     * the student was shown the wrong courses, so nothing goes on the
     * transcript. Audited; Moodle is told, and a Moodle failure doesn't undo
     * the drop (same as EnrollmentService::drop()).
     *
     * @param  list<int>|null  $enrollmentIds
     * @return list<int> the dropped enrollment ids
     */
    public function dropWrong(Student $student, ?array $enrollmentIds, User $actor, ?string $reason = null): array
    {
        $entry = $this->terms->entrySession($student);
        if ($entry === null || ! $this->isNew($student, $entry)) {
            throw EnrollmentException::make('NOT_A_NEW_STUDENT', 'This student is not a new student: their registrations follow the active term.');
        }

        $wrong = $this->wrongRegistrations($student, $entry);
        if ($enrollmentIds !== null) {
            $outside = array_values(array_diff($enrollmentIds, $wrong->pluck('id')->map(fn ($id) => (int) $id)->all()));
            if ($outside !== []) {
                throw EnrollmentException::make('NOT_A_WRONG_REGISTRATION', 'Only registrations outside the admission session can be dropped here: '.implode(', ', $outside).'.');
            }
            $wrong = $wrong->whereIn('id', $enrollmentIds);
        }

        $reason = trim((string) $reason) !== '' ? trim((string) $reason) : 'Registered outside the admission session';
        DB::transaction(function () use ($wrong, $actor, $reason) {
            foreach ($wrong as $e) {
                $old = $e->only(['status', 'dropped_at']);
                $e->update(['status' => 'DROPPED', 'dropped_at' => now()]);
                $this->audit->log([
                    'userId' => $actor->id, 'action' => 'DROP', 'entityType' => 'StudentEnrollment', 'entityId' => $e->id,
                    'oldValues' => $old, 'newValues' => ['status' => 'DROPPED', 'reason' => $reason],
                ]);
            }
        });

        foreach ($wrong as $e) {
            try {
                // Only a registration Moodle already has: pushEnrollment() would
                // otherwise create the Moodle course just to drop from it.
                if (DB::table('moodle_sync_enrollments')->where('enrollment_id', $e->id)->exists()) {
                    $this->moodleSync->pushEnrollment($e->id, $actor);
                }
                // Leave the session's cohort once nothing is left in that session.
                $stillEnrolled = StudentEnrollment::query()->where('student_id', $e->student_id)->where('status', 'ENROLLED')
                    ->whereIn('semester_id', Semester::query()->where('academic_session_id', Semester::query()->whereKey($e->semester_id)->value('academic_session_id'))->select('id'))
                    ->exists();
                if (! $stillEnrolled) {
                    $this->moodleSync->syncCohortMembership($e, add: false);
                }
            } catch (Throwable $ex) {
                Log::warning('Moodle sync failed on entry-term drop', ['enrollmentId' => $e->id, 'error' => $ex->getMessage()]);
            }
        }

        return $wrong->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Put a new student at a level (normally their admission level). Audited. */
    public function setLevel(Student $student, Level $level, User $actor): void
    {
        $entry = $this->terms->entrySession($student);
        if ($entry === null || ! $this->isNew($student, $entry)) {
            throw EnrollmentException::make('NOT_A_NEW_STUDENT', 'This student is not a new student: change their level through promotion instead.');
        }

        $old = ['current_level_id' => $student->current_level_id];
        $student->update(['current_level_id' => $level->id, 'entry_level_id' => $level->id]);
        $this->audit->log([
            'userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $student->id,
            'oldValues' => $old, 'newValues' => ['current_level_id' => $level->id, 'reason' => 'Entry level corrected'],
        ]);
    }

    /**
     * Correct the session a student was admitted into (2026-11-25), or
     * clear the correction ($session null) so the admission record decides
     * again. Kept apart from the admission record itself. Audited.
     */
    public function setEntrySession(Student $student, ?AcademicSession $session, User $actor): void
    {
        $student->loadMissing('program');
        $mp = $student->program?->major_program_id;
        if ($session !== null && $session->major_program_id !== null && $mp !== null && (int) $session->major_program_id !== (int) $mp) {
            throw EnrollmentException::make('SESSION_NOT_FOR_PROGRAMME', "{$session->name} belongs to another major programme than this student's.");
        }

        $old = ['entry_session_id' => $student->getAttribute('entry_session_id'), 'admittedInto' => $this->terms->entrySession($student)?->name];
        $student->forceFill(['entry_session_id' => $session?->id])->save();
        $this->activeByMajorProgram = [];
        $this->audit->log([
            'userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $student->id,
            'oldValues' => $old,
            'newValues' => ['entry_session_id' => $session?->id, 'admittedInto' => $this->terms->entrySession($student->fresh())?->name, 'reason' => $session !== null ? 'Admission session corrected' : 'Admission session correction cleared'],
        ]);
    }

    /** The admission's level, else the program's entry level. */
    public function expectedLevel(Student $student): ?Level
    {
        $admissionId = $this->terms->admissionIdFor($student);
        // Then the entry level rule (2026-11-28): direct entry at the programme's direct entry level.
        $id = ($admissionId !== null ? DB::table('admissions')->where('id', $admissionId)->value('level_id') : null)
            ?? $student->entry_level_id
            ?? app(\App\Modules\Admission\Services\EntryLevelResolver::class)->forChoice(
                \App\Models\Admission\AdmissionProgramChoice::query()->where('user_id', $student->user_id)->latest('id')->first()
            )
            ?? $student->program?->entry_level_id;
        // Direct entry (2026-12-02): never below the direct entry level, even
        // when the admission was made at Level 100.
        $id = app(\App\Modules\Admission\Services\EntryLevelResolver::class)
            ->atLeastDirectEntry($id !== null ? (int) $id : null, $student->entry_mode, $student->program);

        return $id !== null ? Level::query()->find((int) $id) : null;
    }

    private function isNew(Student $student, AcademicSession $entry): bool
    {
        $mp = $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null;
        $key = (string) $mp;
        if (! array_key_exists($key, $this->activeByMajorProgram)) {
            $this->activeByMajorProgram[$key] = AcademicSession::activeFor($mp);
        }
        $active = $this->activeByMajorProgram[$key];

        return $active === null || $entry->id === $active->id || $entry->start_date >= $active->start_date;
    }

    /** @return Collection<int, StudentEnrollment> */
    private function wrongRegistrations(Student $student, AcademicSession $entry): Collection
    {
        return StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('status', 'ENROLLED')
            ->whereNotIn('semester_id', DB::table('semesters')->where('academic_session_id', $entry->id)->select('id'))
            ->with('offering.course')
            ->orderBy('id')
            ->get();
    }

    /** @return array<string, mixed> */
    private function registration(StudentEnrollment $e): array
    {
        $semester = Semester::query()->with('academicSession')->find($e->semester_id);

        return [
            'enrollmentId' => $e->id,
            'courseCode' => $e->offering?->course?->code,
            'courseTitle' => $e->offering?->course?->title,
            'sessionName' => $semester?->academicSession?->name,
            'semesterName' => $semester?->name,
            'enrolledAt' => optional($e->enrolled_at)?->toISOString(),
            'moodleStatus' => DB::table('moodle_sync_enrollments')->where('enrollment_id', $e->id)->value('sync_status'),
        ];
    }

    /** @return array{id: int, name: string}|null */
    private function level(?Level $level): ?array
    {
        return $level !== null ? ['id' => $level->id, 'name' => $level->name] : null;
    }
}
