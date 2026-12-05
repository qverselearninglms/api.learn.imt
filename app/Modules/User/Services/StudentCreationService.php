<?php

namespace App\Modules\User\Services;

use App\Models\Academic\Program;
use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class StudentCreationService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * Create a Student record from a user's accepted Admission.
     *
     * Called by the Payment module when tuition payment is verified, and by
     * UserModuleService::bulkImportUsers() for a `role=student` file row
     * (with $imported = true, which stamps `imported_at` on the created
     * Student row — see that method's docblock for why this path exists).
     * Returns the created Student with loaded relationships.
     */
    public function createFromAdmission(int $userId, bool $imported = false): Student
    {
        return DB::transaction(function () use ($userId, $imported) {
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            abort_if(
                Student::query()->where('user_id', $user->id)->exists(),
                Response::HTTP_CONFLICT,
                'A student record already exists for this user.'
            );

            $admission = $this->findAcceptedAdmission($user->id);
            $application = $admission->application;

            $matricNumber = $this->generateMatricNumber($admission->program_id);

            // Update User record with name from application
            $user->fill(array_filter([
                'first_name' => $application->first_name,
                'middle_name' => $application->middle_name,
                'last_name' => $application->last_name,
                'phone_number' => $application->phone_number,
            ], static fn ($v) => $v !== null));
            $user->save();

            // Create Student record pulling bio-data from AdmissionApplication
            $student = Student::query()->create([
                'user_id' => $user->id,
                'admission_id' => $admission->id,
                'matric_number' => $matricNumber,
                'program_id' => $admission->program_id,
                // Program Structure Depth, README.md §4.B — mirrors
                // whichever of level/cohort the accepted Admission carries
                // (exactly one is ever non-null, per
                // CreateAdmissionRequest::validateProgramStructureFields()).
                // A FOUNDATIONAL admission has neither — no per-student
                // "level" concept, tracked via session/semester on the
                // enrollment records instead.
                // Direct entry never below the direct entry level (2026-12-02).
                'current_level_id' => $deLevel = app(\App\Modules\Admission\Services\EntryLevelResolver::class)->atLeastDirectEntry(
                    $admission->level_id !== null ? (int) $admission->level_id : null,
                    $application->entry_mode,
                    \App\Models\Academic\Program::query()->find($admission->program_id),
                ),
                'entry_level_id' => $deLevel,
                'current_cohort_id' => $admission->cohort_id,
                'entry_mode' => $application->entry_mode,
                'mode_of_study' => $this->resolveModeOfStudy($application->study_mode),
                'admission_date' => $admission->admission_date,
                'status' => 'ACTIVE',
                // Bio-data from admission application
                'date_of_birth' => $application->date_of_birth,
                'gender' => $application->gender,
                'nationality' => $application->nationality,
                'state_of_origin' => $application->state_of_origin,
                'lga_of_origin' => $application->lga_of_origin,
                'religion' => $application->religion,
                'permanent_address' => $application->hometown_address ?? '',
                'contact_address' => $application->contact_address ?? '',
                // Guardian/Next-of-kin
                'guardian_name' => $application->next_of_kin_name,
                'guardian_phone' => $application->next_of_kin_phone_number,
                'guardian_email' => $application->next_of_kin_email,
                'guardian_address' => $application->next_of_kin_address ?? '',
                'passport_photo' => $this->passportPhotoUrl($application),
                'imported_at' => $imported ? now() : null,
            ]);

            // Assign "student" role
            $this->assignStudentRole($user);

            // Backfill studentId on all existing invoices for this user
            Invoice::query()
                ->where('user_id', $user->id)
                ->whereNull('student_id')
                ->update(['student_id' => $student->id]);

            // Update admission matric_number
            $admission->forceFill(['matric_number' => $matricNumber])->save();

            $this->audit->log([
                'userId' => $user->id,
                'action' => 'CREATE',
                'entityType' => 'Student',
                'entityId' => $student->id,
                'newValues' => [
                    'matricNumber' => $matricNumber,
                    'programId' => $admission->program_id,
                    'levelId' => $admission->level_id,
                ],
            ]);
            Log::info('Student record created', ['userId' => $user->id, 'studentId' => $student->id, 'matricNumber' => $matricNumber]);

            return $student->load(['user', 'program', 'currentLevel']);
        });
    }

    /**
     * Orchestrator — AdmissionStageProgressService::maybeCompleteAdmission()
     * calls this instead of createFromAdmission() directly (as of
     * 2026-09-22; was PaymentService::onTuitionPaymentVerified(), removed —
     * see that service's own checkAdmissionCompletion() for why). Tries the
     * formal, fully-
     * reviewed Admission path first (Degree/Part-Time/Foundational — the
     * normal case, unchanged), falling back to createFromProgramChoice()
     * when no ACCEPTED Admission exists at all — the Certificate-track
     * case, where a formal application was deliberately removed from the
     * process (direct product confirmation, 2026-09-17: "That application
     * form was purposely removed so when they are done with their tuition,
     * their status should be changed from applicant to student").
     */
    public function createStudentForUser(int $userId): Student
    {
        $hasAcceptedAdmission = Admission::query()
            ->whereHas('application', fn ($q) => $q->where('user_id', $userId))
            ->where('status', 'ACCEPTED')
            ->exists();

        return $hasAcceptedAdmission
            ? $this->createFromAdmission($userId)
            : $this->createFromProgramChoice($userId);
    }

    /**
     * Bug fixed 2026-09-17, found live: a real Certificate applicant
     * (Emelda Ogayi) fully paid tuition and stayed stuck as "Applicant"
     * forever, hitting "Access Restricted" on /student/courses — because
     * createFromAdmission() (the only thing that promoted an applicant to
     * Student) required a formal Admission row sourcing date of birth,
     * gender, state/LGA of origin, guardian/next-of-kin details, etc. from
     * an AdmissionApplication that a Certificate applicant never creates
     * (their real PROCESS sequence is CHOICE_PROGRAM -> ACCESS_FEE ->
     * TUITION_PAYMENT -> COMPLETED — no application-form stage at all,
     * confirmed live and confirmed deliberate). This builds a Student from
     * AdmissionProgramChoice (program_id/entry_mode/study_mode — the one
     * thing this path DOES record) plus whatever the User row already has
     * from signup (first_name/last_name), leaving every bio-data/guardian
     * column null rather than fabricating plausible-looking but false
     * data — schema-safe as of the migration relaxing those columns to
     * nullable specifically for this path (existing Admission-sourced
     * students are completely unaffected, they already have real values).
     */
    public function createFromProgramChoice(int $userId, ?AdmissionProgramChoice $choice = null): Student
    {
        return DB::transaction(function () use ($userId, $choice) {
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            abort_if(
                Student::query()->where('user_id', $user->id)->exists(),
                Response::HTTP_CONFLICT,
                'A student record already exists for this user.'
            );

            // The applicant's choice in whichever active session it is filed
            // under (2026-10-28) — sessions can be per major program.
            // A given choice (2026-11-26, old portal reconcile) when the session is no longer current.
            $programChoice = $choice ?? AdmissionProgramChoice::currentFor($user->id);

            abort_if($programChoice === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No program choice found for this user — cannot determine which program to enroll them in.');

            $matricNumber = $this->generateMatricNumber($programChoice->program_id);

            // A sequence with a form but no decision step (2026-12-05,
            // Digital Orientation) is admitted from the form itself: its
            // answers are the student's bio-data and cohort.
            $application = AdmissionApplication::query()->where('user_id', $user->id)
                ->where('program_id', $programChoice->program_id)->where('status', '!=', 'denied')->latest('id')->first();
            if ($application !== null) {
                $user->fill(array_filter([
                    'first_name' => $application->first_name,
                    'middle_name' => $application->middle_name,
                    'last_name' => $application->last_name,
                    'phone_number' => $application->phone_number,
                ], static fn ($v) => $v !== null));
                $user->save();
            }

            $student = Student::query()->create([
                'user_id' => $user->id,
                'admission_id' => null,
                'matric_number' => $matricNumber,
                'program_id' => $programChoice->program_id,
                // Entry level rule (2026-11-28): UTME at the programme's
                // entry level, direct entry at its direct entry level, a
                // transfer at the level the admin approved. It used to be
                // null, so registration showed no courses.
                'current_level_id' => $entryLevelId = app(\App\Modules\Admission\Services\EntryLevelResolver::class)->forChoice($programChoice),
                'entry_level_id' => $entryLevelId,
                'current_cohort_id' => $application?->cohort_id,
                'entry_mode' => $programChoice->entry_mode,
                'mode_of_study' => $this->resolveModeOfStudy($programChoice->study_mode),
                'admission_date' => now(),
                'status' => 'ACTIVE',
                'date_of_birth' => $application?->date_of_birth,
                'gender' => $application?->gender,
                'nationality' => $application?->nationality ?? 'Nigerian',
                'state_of_origin' => $application?->state_of_origin,
                'lga_of_origin' => $application?->lga_of_origin,
                'religion' => $application?->religion,
                'permanent_address' => $application?->hometown_address,
                'contact_address' => $application?->contact_address,
                'guardian_name' => $application?->next_of_kin_name,
                'guardian_phone' => $application?->next_of_kin_phone_number,
                'guardian_email' => $application?->next_of_kin_email,
                'guardian_address' => $application?->next_of_kin_address,
                'passport_photo' => $application !== null ? $this->passportPhotoUrl($application) : null,
                'imported_at' => null,
            ]);

            // Admitted without an admin's review: the application is approved with it.
            if ($application !== null && $application->status !== 'approved') {
                $application->update(['status' => 'approved', 'reviewed_at' => now(), 'review_comments' => 'Admitted automatically: this programme has no admission decision step.']);
            }

            $this->assignStudentRole($user);

            Invoice::query()
                ->where('user_id', $user->id)
                ->whereNull('student_id')
                ->update(['student_id' => $student->id]);

            $this->audit->log([
                'userId' => $user->id,
                'action' => 'CREATE',
                'entityType' => 'Student',
                'entityId' => $student->id,
                'newValues' => [
                    'matricNumber' => $matricNumber,
                    'programId' => $programChoice->program_id,
                    'source' => 'programChoice (no formal Admission — Certificate-track)',
                    'cohortId' => $application?->cohort_id,
                ],
            ]);
            Log::info('Student record created from program choice (no formal Admission)', ['userId' => $user->id, 'studentId' => $student->id, 'matricNumber' => $matricNumber]);

            return $student->load(['user', 'program']);
        });
    }

    /**
     * Generate a matric number in the format: {PROG_CODE}/{YEAR}/{SEQUENCE}
     * Example: CSC/2025/001
     */
    public function generateMatricNumber(int $programId): string
    {
        $program = Program::query()->findOrFail($programId);
        $year = now()->year;
        $prefix = strtoupper($program->code) . '/' . $year . '/';

        $lastStudent = Student::query()
            ->where('matric_number', 'like', $prefix . '%')
            ->orderByDesc('matric_number')
            ->first();

        if ($lastStudent) {
            $parts = explode('/', $lastStudent->matric_number);
            $nextSeq = (int) end($parts) + 1;
        } else {
            $nextSeq = 1;
        }

        return $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
    }

    private function findAcceptedAdmission(int $userId): Admission
    {
        $admission = Admission::query()
            ->with(['application', 'program'])
            ->whereHas('application', fn ($q) => $q->where('user_id', $userId))
            ->where('status', 'ACCEPTED')
            ->first();

        abort_unless(
            $admission instanceof Admission,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'No accepted admission found for this user.'
        );

        return $admission;
    }

    /**
     * Backend brief item 10.6 (2026-09-28): the passport photo verified at
     * admission never reached the student record — `personal_info.
     * passport_url` was always populated on the application, but
     * `students.passport_photo`/`users.avatar` stayed null, so the ID
     * card, exam docket and course form (all of which need a real photo)
     * had nothing to use. Copied once, at creation, from the same
     * `passport`-type ApplicationDocument the admission-review screen
     * itself already reads.
     */
    private function passportPhotoUrl(AdmissionApplication $application): ?string
    {
        $application->loadMissing('documents');
        $passport = $application->documents->firstWhere('document_type', 'passport');
        if ($passport === null) {
            return null;
        }

        return \App\Modules\Document\Services\DocumentStorage::urlFor($passport->file_path, route('admissions.applications.documents.download', [
            'applicationId' => $passport->application_id,
            'docId' => $passport->id,
        ]));
    }

    private function resolveModeOfStudy(?string $studyMode): string
    {
        return match (strtolower($studyMode ?? 'full_time')) {
            'online' => 'DISTANCE',
            'offline' => 'FULL_TIME',
            'part_time' => 'PART_TIME',
            'sandwich' => 'SANDWICH',
            default => 'FULL_TIME',
        };
    }

    /**
     * Promotes applicant -> student: attaches `student`, detaches
     * `applicant` if present. A one-time-current-status swap, not an
     * accumulation — see RegistrationController::register()'s docblock.
     */
    private function assignStudentRole(User $user): void
    {
        $studentRole = Role::query()->firstOrCreate(
            ['name' => 'student'],
            ['description' => 'Student']
        );

        UserRole::query()->firstOrCreate([
            'user_id' => $user->id,
            'role_id' => $studentRole->id,
        ]);

        $applicantRoleId = Role::query()->where('name', 'applicant')->value('id');

        if ($applicantRoleId !== null) {
            UserRole::query()->where('user_id', $user->id)->where('role_id', $applicantRoleId)->delete();
        }
    }
}
