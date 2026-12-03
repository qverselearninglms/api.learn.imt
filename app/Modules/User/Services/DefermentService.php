<?php

namespace App\Modules\User\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use App\Models\User\StudentDeferment;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Enrollment\Services\EnrollmentService;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\User\Exceptions\UserException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deferment of admission (2026-12-03), the way a registry does it:
 *
 *  - only a newly admitted student (no session completed yet) may apply,
 *    one request at a time, to start one or two academic years later;
 *  - they give a reason (financial, health, family, work, travel, other)
 *    and can cancel while it is pending;
 *  - an admin approves or rejects it with a note, and the student is told.
 *
 * An approval makes the student DEFERRED, moves their admission session to
 * the year they defer to (once that session exists), marks this session's
 * standing DEFERRED and drops the courses registered before it. When the
 * year comes they resume on the Readmission & Reinstatement screen.
 */
class DefermentService
{
    public const CATEGORIES = ['FINANCIAL', 'HEALTH', 'FAMILY', 'WORK', 'TRAVEL', 'OTHER'];

    public const STATUSES = ['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED'];

    /** How many academic years after the admission year a student may defer to. */
    public const MAX_YEARS = 2;

    public function __construct(
        private readonly ActiveTermResolver $terms,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /** The student's own view: can they apply, to which years, and their requests. */
    public function mine(Student $student): array
    {
        $student->loadMissing('program');
        $entry = $this->terms->entrySession($student);
        $blocked = $this->whyNot($student, $entry);

        return [
            'eligible' => $blocked === null,
            'notEligibleReason' => $blocked,
            'status' => $student->status,
            'admissionSession' => $entry !== null ? ['id' => $entry->id, 'name' => $entry->name] : null,
            'years' => $entry !== null ? $this->years($student, $entry) : [],
            'categories' => self::CATEGORIES,
            'requests' => StudentDeferment::query()->where('student_id', $student->id)->latest('id')->get()
                ->map(fn ($d) => $this->entry($d))->all(),
        ];
    }

    /** Supporting documents per request (2026-12-03). */
    public const MAX_DOCUMENTS = 5;

    /**
     * @param  array{targetYear: string, reasonCategory: string, reason: string}  $data
     * @param  list<\Illuminate\Http\UploadedFile>  $documents
     */
    public function apply(Student $student, array $data, array $documents = []): StudentDeferment
    {
        $student->loadMissing('program');
        $entry = $this->terms->entrySession($student);
        $blocked = $this->whyNot($student, $entry);
        if ($blocked !== null) {
            throw UserException::make('NOT_ELIGIBLE', $blocked, 422);
        }
        $year = collect($this->years($student, $entry))->firstWhere('year', $data['targetYear']);
        if ($year === null) {
            throw UserException::make('YEAR_NOT_ALLOWED', 'Choose one of the academic years offered.', 422);
        }

        $record = StudentDeferment::query()->create([
            'student_id' => $student->id,
            'from_session_id' => $entry->id,
            'target_year' => $year['year'],
            'target_session_id' => $year['sessionId'],
            'reason_category' => $data['reasonCategory'],
            'reason' => trim($data['reason']),
            'status' => 'PENDING',
        ]);
        $this->audit->log(['userId' => $student->user_id, 'action' => 'DEFERMENT_REQUESTED', 'entityType' => 'Student', 'entityId' => $student->id,
            'newValues' => ['defermentId' => $record->id, 'targetYear' => $record->target_year, 'reasonCategory' => $record->reason_category]]);
        $this->storeDocuments($record, $documents);

        return $record;
    }

    /**
     * Add supporting documents to the student's own pending request.
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $documents
     */
    public function addDocuments(StudentDeferment $record, Student $student, array $documents): StudentDeferment
    {
        if ((int) $record->student_id !== (int) $student->id) {
            throw UserException::make('NOT_YOURS', 'This is not your request.', 403);
        }
        if ($record->status !== 'PENDING') {
            throw UserException::make('NOT_PENDING', 'Documents can only be added while the request is waiting for a decision.', 422);
        }
        $this->storeDocuments($record, $documents);

        return $record->refresh();
    }

    /** @param list<\Illuminate\Http\UploadedFile> $documents */
    private function storeDocuments(StudentDeferment $record, array $documents): void
    {
        if ($documents === []) {
            return;
        }
        if ($record->documents()->count() + count($documents) > self::MAX_DOCUMENTS) {
            throw UserException::make('TOO_MANY_DOCUMENTS', 'A request can have at most '.self::MAX_DOCUMENTS.' documents.', 422);
        }
        foreach ($documents as $file) {
            $name = mb_substr($file->getClientOriginalName() ?: 'document', 0, 200);
            $stored = \App\Modules\Document\Services\DocumentStorage::store(
                $file, "deferments/{$record->student_id}", $record->id.'-'.\Illuminate\Support\Str::random(10).'.'.($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin')
            );
            $record->documents()->create([
                'file_name' => $name,
                'file_path' => $stored,
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
            ]);
        }
    }

    public function cancel(StudentDeferment $record, Student $student): StudentDeferment
    {
        if ((int) $record->student_id !== (int) $student->id) {
            throw UserException::make('NOT_YOURS', 'This is not your request.', 403);
        }
        if ($record->status !== 'PENDING') {
            throw UserException::make('NOT_PENDING', 'Only a pending request can be cancelled.', 422);
        }
        $record->update(['status' => 'CANCELLED', 'decided_at' => now()]);

        return $record;
    }

    /**
     * @param  list<int>|null  $majorProgramIds
     * @return list<array<string, mixed>>
     */
    public function list(?array $majorProgramIds, ?string $status, ?string $search): array
    {
        return StudentDeferment::query()
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->whereHas('student', function ($q) use ($majorProgramIds, $search) {
                if ($majorProgramIds !== null) {
                    $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $majorProgramIds ?: [0]));
                }
                if ($search !== null && trim($search) !== '') {
                    $q->search($search);
                }
            })
            ->orderByRaw("CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END")
            ->latest('id')->limit(500)->get()
            ->map(fn ($d) => $this->entry($d))->all();
    }

    public function approve(StudentDeferment $record, User $actor, ?string $note): StudentDeferment
    {
        $this->assertPending($record);
        $student = Student::query()->with('program', 'user')->findOrFail($record->student_id);
        if ($student->status !== 'ACTIVE') {
            throw UserException::make('STATUS_CHANGED', "This student is now {$student->status}, so the deferment can't be approved.", 422);
        }
        // The target session may have been created since the request.
        $target = $record->target_session_id !== null
            ? AcademicSession::query()->find($record->target_session_id)
            : $this->sessionNamed($student, $record->target_year);

        $toDrop = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('status', 'ENROLLED')
            ->when($target?->start_date !== null,
                fn ($q) => $q->whereIn('semester_id', DB::table('semesters')->whereIn('academic_session_id',
                    DB::table('academic_sessions')->where('start_date', '<', $target->start_date)->select('id'))->select('id')))
            ->pluck('id')->all();

        DB::transaction(function () use ($record, $student, $target, $actor, $note, $toDrop) {
            $record->update([
                'status' => 'APPROVED',
                'target_session_id' => $target?->id,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'previous_status' => $student->status,
                'previous_entry_session_id' => $student->getAttribute('entry_session_id'),
                'dropped_enrollment_ids' => $toDrop,
            ]);
            DB::table('students')->where('id', $student->id)->update(array_filter([
                'status' => 'DEFERRED',
                'entry_session_id' => $target?->id,
            ], fn ($v) => $v !== null) + ['updated_at' => now()]);
            if ($record->from_session_id !== null) {
                StudentSessionStanding::query()->where('student_id', $student->id)->where('academic_session_id', $record->from_session_id)
                    ->where('state', 'OPEN')->update(['registration_status' => 'DEFERRED']);
            }
            $this->audit->log(['userId' => $actor->id, 'action' => 'DEFERMENT_APPROVED', 'entityType' => 'Student', 'entityId' => $student->id,
                'oldValues' => ['status' => $student->status],
                'newValues' => ['status' => 'DEFERRED', 'defermentId' => $record->id, 'targetYear' => $record->target_year, 'reason' => "Admission deferred to {$record->target_year}"]]);
        });

        // Courses registered before the year they defer to are dropped (and
        // unenrolled in Moodle). A drop the normal rules refuse is closed directly.
        $enrollments = app(EnrollmentService::class);
        foreach ($toDrop as $id) {
            $e = StudentEnrollment::query()->find($id);
            if ($e === null || $e->status !== 'ENROLLED') {
                continue;
            }
            try {
                $enrollments->drop($e, "Admission deferred to {$record->target_year}", $actor);
            } catch (Throwable $ex) {
                Log::warning('Deferment drop fell back to a direct close', ['enrollmentId' => $id, 'error' => $ex->getMessage()]);
                $e->update(['status' => 'DROPPED', 'dropped_at' => now()]);
            }
        }

        $this->notify($student, 'Deferment approved', "Your request to defer your admission to {$record->target_year} has been approved."
            .($record->decision_note ? " Note: {$record->decision_note}" : '')
            .' When that academic year begins, the admissions office will resume your studies.', $actor);

        return $record->refresh();
    }

    public function reject(StudentDeferment $record, User $actor, string $note): StudentDeferment
    {
        $this->assertPending($record);
        $record->update(['status' => 'REJECTED', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => trim($note)]);
        $student = Student::query()->with('user')->find($record->student_id);
        $this->audit->log(['userId' => $actor->id, 'action' => 'DEFERMENT_REJECTED', 'entityType' => 'Student', 'entityId' => $record->student_id,
            'newValues' => ['defermentId' => $record->id, 'note' => trim($note)]]);
        if ($student !== null) {
            $this->notify($student, 'Deferment not approved', "Your request to defer your admission to {$record->target_year} was not approved. Reason: ".trim($note), $actor);
        }

        return $record->refresh();
    }

    /** The approved deferment a DEFERRED student is waiting out, if any. */
    public function approvedFor(Student $student): ?StudentDeferment
    {
        return StudentDeferment::query()->where('student_id', $student->id)->where('status', 'APPROVED')->latest('id')->first();
    }

    /** @return array<string, mixed> */
    public function entry(StudentDeferment $d): array
    {
        $d->loadMissing('student.user', 'student.program', 'fromSession', 'targetSession', 'decidedBy');
        $u = $d->student?->user;

        return [
            'id' => $d->id,
            'studentId' => $d->student_id,
            'name' => $u !== null ? trim($u->first_name.' '.$u->last_name) : null,
            'email' => $u?->email,
            'matricNumber' => $d->student?->matric_number,
            'programName' => $d->student?->program?->name,
            'studentStatus' => $d->student?->status,
            'fromSession' => $d->fromSession ? ['id' => $d->fromSession->id, 'name' => $d->fromSession->name] : null,
            'targetYear' => $d->target_year,
            'targetSession' => $d->targetSession ? ['id' => $d->targetSession->id, 'name' => $d->targetSession->name] : null,
            'reasonCategory' => $d->reason_category,
            'reason' => $d->reason,
            'status' => $d->status,
            'submittedAt' => $d->created_at?->toIso8601String(),
            'decidedAt' => $d->decided_at?->toIso8601String(),
            'decidedBy' => $d->decidedBy ? trim($d->decidedBy->first_name.' '.$d->decidedBy->last_name) : null,
            'decisionNote' => $d->decision_note,
            'droppedCourses' => is_array($d->dropped_enrollment_ids) ? count($d->dropped_enrollment_ids) : 0,
            'documents' => $d->documents()->orderBy('id')->get()->map(fn ($doc) => [
                'id' => $doc->id,
                'fileName' => $doc->file_name,
                'mimeType' => $doc->mime_type,
                'fileSize' => $doc->file_size !== null ? (int) $doc->file_size : null,
                // A public link where the files live on Cloudinary; otherwise download through the API.
                'url' => \App\Modules\Document\Services\DocumentStorage::isUrl($doc->file_path) ? $doc->file_path : null,
                'downloadPath' => "/users/students/deferments/{$d->id}/documents/{$doc->id}/download",
                'uploadedAt' => $doc->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    // ---------------------------------------------------------------- helpers

    private function whyNot(Student $student, ?AcademicSession $entry): ?string
    {
        if ($student->status !== 'ACTIVE') {
            return $student->status === 'DEFERRED'
                ? 'Your admission is already deferred.'
                : "Your status is {$student->status}, so you can't apply to defer your admission.";
        }
        if ($entry === null) {
            return "The session you were admitted into isn't on record. Contact the admissions office.";
        }
        if (StudentSessionStanding::query()->where('student_id', $student->id)->where('state', 'FINALIZED')->exists()) {
            return 'Only newly admitted students can defer their admission. You have already completed a session; ask the admissions office about a leave of absence instead.';
        }
        if (StudentDeferment::query()->where('student_id', $student->id)->where('status', 'PENDING')->exists()) {
            return 'You already have a request waiting for a decision.';
        }

        return null;
    }

    /** @return list<array{year: string, sessionId: ?int, exists: bool}> the next MAX_YEARS academic years after the admission year */
    private function years(Student $student, AcademicSession $entry): array
    {
        $start = preg_match('/^(\d{4})/', (string) $entry->name, $m) ? (int) $m[1] : (int) ($entry->start_date?->format('Y') ?? now()->year);
        $out = [];
        for ($i = 1; $i <= self::MAX_YEARS; $i++) {
            $name = ($start + $i).'/'.($start + $i + 1);
            $session = $this->sessionNamed($student, $name);
            $out[] = ['year' => $name, 'sessionId' => $session?->id, 'exists' => $session !== null];
        }

        return $out;
    }

    private function sessionNamed(Student $student, string $name): ?AcademicSession
    {
        $mp = $student->program?->major_program_id;

        return AcademicSession::query()->where('name', $name)
            ->where(fn ($q) => $q->where('major_program_id', $mp)->orWhereNull('major_program_id'))
            ->orderByRaw('major_program_id IS NULL')->first();
    }

    private function assertPending(StudentDeferment $record): void
    {
        if ($record->status !== 'PENDING') {
            throw UserException::make('NOT_PENDING', "This request is already {$record->status}.", 422);
        }
    }

    private function notify(Student $student, string $subject, string $body, User $actor): void
    {
        try {
            $this->notifications->send(['userId' => $student->user_id, 'channel' => 'IN_APP', 'subject' => $subject, 'body' => $body], $actor);
        } catch (Throwable $e) {
            Log::warning('Deferment notification failed', ['studentId' => $student->id, 'error' => $e->getMessage()]);
        }
    }
}
