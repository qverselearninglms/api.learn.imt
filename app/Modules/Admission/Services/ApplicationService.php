<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\Program;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionCycle;
use App\Models\Admission\AdmissionCycleRequirement;
use App\Models\Admission\ApplicationAcademicRecord;
use App\Models\Document\ApplicationDocument;
use App\Models\Notification\NotificationTemplate;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Document\Services\DocumentStorage;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Fee\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * admission_workflow.md §1-2, §6, plus the admission_README.md "Frontend
 * Contract Changes Required" addendum (§1-6).
 *
 * TO RETRIEVE AN ADMISSION DOCUMENT'S URL (frontend or manual testing):
 * don't read file_path directly — it's an internal storage key on the
 * 'local' disk. Call urlFor($document), or read the 'url'/'downloadUrl'
 * field ApplicationController already puts on every serialized document.
 * File storage itself is shared with the Document module via
 * DocumentStorage — see its class doc for the full explanation.
 */
class ApplicationService
{
    private const ENTRY_MODE_TO_DB = ['utme' => 'UTME', 'direct_entry' => 'DIRECT_ENTRY', 'transfer' => 'TRANSFER'];
    private const GENDER_TO_DB = ['male' => 'MALE', 'female' => 'FEMALE'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly NotificationService $notification,
        private readonly AdmissionStepService $steps,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function submit(User $user, array $payload): AdmissionApplication
    {
        // Dynamic Admission (added 2026-09-14) — engaged only when the
        // caller sends the new `answers[stepKey][fieldKey]` payload;
        // everything below this branch is the original hardcoded path,
        // completely untouched, for the old flat-key payload (README §5's
        // transition rule).
        if (isset($payload['answers'])) {
            return $this->admitWithoutDecision($user, $this->submitWithAnswers($user, $payload));
        }

        $this->ensureApplicationFeePaid($user);
        $this->ensureNoExistingApplication($user);
        $this->ensureAdmissionCycleAllows($payload);

        $application = DB::transaction(function () use ($user, $payload): AdmissionApplication {
            $application = $this->saveApplication($user, [
                'session_id' => $payload['sessionId'],
                'program_id' => $payload['programId'],
                'entry_mode' => $payload['entryMode'],
                'first_name' => $payload['firstName'],
                'middle_name' => $payload['middleName'] ?? null,
                'last_name' => $payload['lastName'],
                'email' => $payload['email'],
                'phone_number' => $payload['phoneNumber'],
                'date_of_birth' => $payload['dob'],
                'gender' => $payload['gender'],
                'nationality' => $payload['nationality'] ?? 'Nigerian',
                'state_of_origin' => $payload['stateOfOrigin'],
                'lga_of_origin' => $payload['lga'],
                'religion' => $payload['religion'],
                'hometown' => $payload['hometown'],
                'hometown_address' => $payload['hometown_address'],
                'contact_address' => $payload['contact_address'],
                'has_disability' => $payload['has_disability'],
                'disability' => $payload['disability'] ?? null,
                'has_sponsor' => $payload['has_sponsor'],
                'sponsor_name' => $payload['sponsor_name'] ?? null,
                'sponsor_relationship' => $payload['sponsor_relationship'] ?? null,
                'sponsor_email' => $payload['sponsor_email'] ?? null,
                'sponsor_contact_address' => $payload['sponsor_contact_address'] ?? null,
                'sponsor_phone_number' => $payload['sponsor_phone_number'] ?? null,
                'next_of_kin_name' => $payload['next_of_kin_name'],
                'next_of_kin_relationship' => $payload['next_of_kin_relationship'],
                'next_of_kin_phone_number' => $payload['next_of_kin_phone_number'],
                'next_of_kin_address' => $payload['next_of_kin_address'],
                'next_of_kin_email' => $payload['next_of_kin_email'] ?? null,
                'is_next_of_kin_primary_contact' => $payload['is_next_of_kin_primary_contact'] ?? false,
                'next_of_kin_alt_phone' => $payload['next_of_kin_alternate_phone_number'] ?? null,
                'next_of_kin_occupation' => $payload['next_of_kin_occupation'] ?? null,
                'next_of_kin_workplace' => $payload['next_of_kin_workplace'] ?? null,
                'awaiting_result' => $payload['awaiting_result'],
                'combined_result' => $payload['combined_result'] ?? null,
                'first_sitting_type' => $payload['first_sitting_type'] ?? null,
                'first_sitting_year' => $payload['first_sitting_year'] ?? null,
                'first_sitting_exam_number' => $payload['first_sitting_exam_number'] ?? null,
                'second_sitting_type' => $payload['second_sitting_type'] ?? null,
                'second_sitting_year' => $payload['second_sitting_year'] ?? null,
                'second_sitting_exam_number' => $payload['second_sitting_exam_number'] ?? null,
                'start_term' => $payload['startTerm'],
                'study_mode' => $payload['studyMode'],
                'agreed_to_terms' => (bool) $payload['agreeToTerms'],
                'status' => 'pending',
                'custom_fields' => $this->validateAndBuildCustomFields($payload['customFields'] ?? [], (int) $payload['programId']),
            ]);

            $this->storeDocuments($application, $payload);
            $this->replaceAcademicRecords($application, $payload['academic_records'] ?? null);

            $this->audit->log([
                'userId' => $user->id,
                'action' => $application->resubmission_count > 0 ? 'RESUBMIT' : 'CREATE',
                'entityType' => 'AdmissionApplication',
                'entityId' => $application->id,
                'newValues' => ['applicationNumber' => $application->application_number, 'status' => 'pending', 'resubmission' => (int) $application->resubmission_count],
            ]);
            Log::info('Admission application submitted', ['userId' => $user->id, 'applicationId' => $application->id, 'applicationNumber' => $application->application_number]);

            return $application;
        });
        $this->notifyReceivedAfterResponse($application, $user);

        return $this->admitWithoutDecision($user, $application->fresh(['documents', 'academicRecords']));
    }

    /**
     * 2026-12-05 (Digital Orientation): a programme whose admission process
     * has no decision step admits the applicant as soon as the form is in:
     * the sequence has reached its COMPLETE stage, so the applicant becomes
     * a student now (maybeCompleteAdmission()), in the cohort the form chose.
     * Any sequence with a decision step is untouched: it isn't complete yet.
     */
    private function admitWithoutDecision(User $user, AdmissionApplication $application): AdmissionApplication
    {
        try {
            app(AdmissionStageProgressService::class)->maybeCompleteAdmission($user);
        } catch (Throwable $e) {
            Log::warning('Admission completion check failed after submission', ['userId' => $user->id, 'applicationId' => $application->id, 'error' => $e->getMessage()]);
        }

        return $application->refresh();
    }

    /**
     * Dynamic Admission, API_CONTRACTS.md §3.4 — the answers-based
     * submission path. Same pre-checks and post-submission side effects
     * (notification, email) as submit()'s old path; the only real
     * difference is how the row's fields are resolved — through
     * ApplicationFormResolver against this program's configured FORM
     * steps instead of a fixed list of payload keys.
     *
     * @param array<string, mixed> $payload
     */
    private function submitWithAnswers(User $user, array $payload): AdmissionApplication
    {
        $this->ensureApplicationFeePaid($user);
        $this->ensureNoExistingApplication($user);
        $this->ensureAdmissionCycleAllows($payload);

        $resolved = app(ApplicationFormResolver::class)->resolve(
            (int) $payload['programId'],
            (array) $payload['answers'],
            $this->flattenAnswerFiles((array) $payload['answers']),
            $this->legacyBoundFiles($payload)
        );

        if (array_key_exists('cohort_id', $resolved['columns'])) {
            $resolved['columns']['cohort_id'] = $this->cohortIdFor($resolved['columns']['cohort_id'], (int) $payload['programId']);
        }

        // A photo or document the browser sent that the form did not ask for
        // (a form without a Documents step) is kept, not thrown away, so the
        // admins can still see it (2026-11-19).
        $resolved['documents'] = array_merge($resolved['documents'], $this->uncollectedBoundFiles($payload, $resolved['documents']));

        // Every document uploaded at once, before the transaction (2026-11-19):
        // one at a time inside it, a few phone photos to Cloudinary kept the
        // applicant waiting until the browser gave up (ERR_TIMED_OUT) and
        // held the database transaction open the whole time.
        $uploads = [];
        foreach ($resolved['documents'] as $i => $doc) {
            $uploads["d$i"] = [$doc['file'], "admissions/u{$user->id}", sprintf('%d_%d_d%d_%s', $user->id, now()->timestamp, $i, $doc['file']->getClientOriginalName())];
        }
        $paths = DocumentStorage::storeMany($uploads);

        $application = DB::transaction(function () use ($user, $payload, $resolved, $paths): AdmissionApplication {
            $application = $this->saveApplication($user, array_merge([
                'session_id' => $payload['sessionId'],
                'program_id' => $payload['programId'],
                'entry_mode' => $payload['entryMode'],
                'first_name' => $payload['firstName'],
                'middle_name' => $payload['middleName'] ?? null,
                'last_name' => $payload['lastName'],
                'email' => $payload['email'],
                'phone_number' => $payload['phoneNumber'],
                'nationality' => $payload['nationality'] ?? 'Nigerian',
                'start_term' => $payload['startTerm'],
                'study_mode' => $payload['studyMode'],
                'agreed_to_terms' => (bool) $payload['agreeToTerms'],
                'status' => 'pending',
                'answers' => $resolved['unboundAnswers'],
                'form_snapshot' => $resolved['snapshot'],
                'form_version' => 1,
            ], $resolved['columns']));

            foreach ($resolved['documents'] as $i => $doc) {
                ApplicationDocument::query()->create([
                    'application_id' => $application->id,
                    'document_type' => $doc['documentType'],
                    'file_name' => $doc['file']->getClientOriginalName(),
                    'file_path' => $paths["d$i"],
                    'file_size' => $doc['file']->getSize(),
                    'mime_type' => $doc['file']->getClientMimeType(),
                    'uploaded_at' => now(),
                    'created_at' => now(),
                ]);
            }

            $this->replaceAcademicRecords($application, $payload['academic_records'] ?? null);

            $this->audit->log([
                'userId' => $user->id, 'action' => $application->resubmission_count > 0 ? 'RESUBMIT' : 'CREATE', 'entityType' => 'AdmissionApplication', 'entityId' => $application->id,
                'newValues' => ['applicationNumber' => $application->application_number, 'status' => 'pending', 'formVersion' => 1, 'resubmission' => (int) $application->resubmission_count],
            ]);
            Log::info('Admission application submitted via answers', ['userId' => $user->id, 'applicationId' => $application->id, 'applicationNumber' => $application->application_number]);

            return $application;
        });
        $this->notifyReceivedAfterResponse($application, $user);

        return $application->fresh(['documents', 'academicRecords']);
    }

    /**
     * The `cohortId` field's answer (2026-12-05): a cohort code or id of the
     * chosen programme. Anything else is refused, never stored as a guess.
     */
    private function cohortIdFor(mixed $answer, int $programId): ?int
    {
        if ($answer === null || $answer === '') {
            return null;
        }

        $cohorts = DB::table('cohorts')->where('program_id', $programId);
        $id = (clone $cohorts)->where('code', (string) $answer)->value('id')
            ?? (is_numeric($answer) ? (clone $cohorts)->where('id', (int) $answer)->value('id') : null);

        if ($id === null) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode(['errors' => ['cohortId' => ['The chosen cohort is not part of this programme.']]]));
        }

        return (int) $id;
    }

    /**
     * The "application received" notice and email (2026-11-19): sent after
     * the applicant has their answer, not while they wait - the email is a
     * call to the mail provider, and it was made inside the transaction.
     */
    private function notifyReceivedAfterResponse(AdmissionApplication $application, User $user): void
    {
        $send = function () use ($application, $user): void {
            try {
                $this->notification->send([
                    'userId' => $user->id, 'channel' => 'IN_APP', 'subject' => 'Application Received',
                    'body' => sprintf('Your admission application (%s) has been received and is under review.', $application->application_number),
                ], $user);
                $this->sendApplicationReceivedEmail($application, $user);
            } catch (Throwable $e) {
                Log::warning('Application received notification failed', ['userId' => $user->id, 'applicationId' => $application->id, 'error' => $e->getMessage()]);
            }
        };
        // Web requests: after the response is flushed (PHP-FPM). Console and tests: straight away.
        app()->runningInConsole() ? $send() : app()->terminating($send);
    }

    /** @param array<string, mixed> $answers @return array<string, mixed> {"stepKey.fieldKey": UploadedFile|UploadedFile[]} */
    private function flattenAnswerFiles(array $answers): array
    {
        $files = [];
        foreach ($answers as $stepKey => $fields) {
            foreach ((array) $fields as $fieldKey => $value) {
                if ($value instanceof UploadedFile || (is_array($value) && ($value[0] ?? null) instanceof UploadedFile)) {
                    $files["{$stepKey}.{$fieldKey}"] = $value;
                }
            }
        }

        return $files;
    }

    /**
     * Bug fixed 2026-09-16, confirmed live ("The field 'Passport Photograph'
     * is required." even when a real JPG was submitted): the frontend
     * deliberately sends bound SYSTEM file fields (passport,
     * first_school_leaving, o_level, first_sitting_result,
     * second_sitting_result) at their old flat multipart keys even when
     * `answers` is also present — see buildDynamicPayload() in the
     * run.online repo's dynamic-form.ts, which explicitly skips adding a
     * systemKey'd file field into `answers` with the comment "System files
     * already travel under their flat multipart keys — don't upload them
     * twice." submitWithAnswers() switching entirely to the answers-based
     * path the moment ANY `answers` key exists (e.g. one unrelated custom
     * dynamic field) meant these flat-keyed files were silently never
     * looked at — ApplicationFormResolver::resolve() only ever checked
     * $files["{stepKey}.{fieldKey}"], never the flat legacy keys. This
     * builds that flat fallback bag so resolve() can check both.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> {"fieldKey": UploadedFile|UploadedFile[]}
     */
    private function legacyBoundFiles(array $payload): array
    {
        $keys = ['passport', 'first_school_leaving', 'o_level', 'first_sitting_result', 'second_sitting_result', 'other_documents'];
        $files = [];

        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            if ($value instanceof UploadedFile || (is_array($value) && ($value[0] ?? null) instanceof UploadedFile)) {
                $files[$key] = $value;
            }
        }

        return $files;
    }

    /**
     * @param list<array{file: UploadedFile, documentType: string, key?: string}> $collected
     * @return list<array{file: UploadedFile, documentType: string, key: string}>
     */
    private function uncollectedBoundFiles(array $payload, array $collected): array
    {
        $types = ['passport' => 'passport', 'first_school_leaving' => 'firstSchoolLeaving', 'o_level' => 'oLevel', 'first_sitting_result' => 'firstSittingResult', 'second_sitting_result' => 'secondSittingResult', 'other_documents' => 'other'];
        $taken = array_map(fn ($d) => spl_object_id($d['file']), $collected);
        $extra = [];
        foreach ($this->legacyBoundFiles($payload) as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $i => $file) {
                if ($file instanceof UploadedFile && ! in_array(spl_object_id($file), $taken, true)) {
                    $extra[] = ['file' => $file, 'documentType' => $types[$key] ?? $key, 'key' => is_array($value) ? "{$key}_{$i}" : $key];
                }
            }
        }

        return $extra;
    }

    /**
     * Mirrors AdmissionOfferService::sendOfferEmail() — template resolved by
     * name, own try/catch at the call site so an email outage never rolls
     * back the application submission itself.
     */
    private function sendApplicationReceivedEmail(AdmissionApplication $application, User $user): void
    {
        $templateId = NotificationTemplate::query()->where('name', 'application_received_email')->value('id');

        $application->loadMissing('program.majorProgram');
        // Production 2026-11-19: no template was ever created, so no applicant
        // got this email. A built-in text is sent instead; a template named
        // application_received_email, once an admin creates it, is preferred.
        [$subject, $body] = $templateId !== null ? ['', ''] : [
            'Application received: ' . $application->application_number,
            sprintf(
                "Dear %s,\n\nWe have received your application for admission to %s.\n\nApplication number: %s\nProgramme: %s\n\nYour application is now being reviewed. We will contact you by email if anything is missing. You can follow its progress by signing in to the portal at %s.\n\nRegards,\nAdmissions, %s",
                trim($application->first_name . ' ' . $application->last_name) ?: 'Applicant',
                $application->program?->majorProgram?->name ?? 'Institute of Management and Technology',
                $application->application_number,
                $application->program?->name ?? 'N/A',
                rtrim((string) config('app.frontend_url', config('app.url')), '/'),
                $application->program?->majorProgram?->name ?? 'Institute of Management and Technology',
            ),
        ];

        $this->notification->send([
            'userId' => $user->id,
            'templateId' => $templateId,
            'subject' => $subject,
            'body' => $body,
            'channel' => 'EMAIL',
            'variables' => [
                'applicationNumber' => $application->application_number,
                'programName' => $application->program?->name,
            ],
        ], $user);
    }

    /**
     * admission_README.md addendum §4 — nested partial payload grouped as
     * personal_info / academic_records / program_choice. `documents` is
     * intentionally not handled here — §5's dedicated add/replace endpoints
     * are the actual mechanism for changing an application's documents.
     *
     * @param array<string, mixed> $payload
     */
    public function update(AdmissionApplication $application, User $user, array $payload): AdmissionApplication
    {
        abort_unless($application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You may only update your own application.');
        abort_unless($application->status === 'pending', Response::HTTP_BAD_REQUEST, 'Only applications still in pending status may be updated.');

        $updates = [];

        if (isset($payload['personal_info'])) {
            $info = $payload['personal_info'];
            $map = [
                'first_name' => 'first_name', 'middle_name' => 'middle_name', 'last_name' => 'last_name',
                'date_of_birth' => 'date_of_birth', 'nationality' => 'nationality',
                'state_of_origin' => 'state_of_origin', 'lga' => 'lga_of_origin',
                'phone' => 'phone_number', 'email' => 'email', 'address' => 'contact_address',
            ];
            foreach ($map as $inputKey => $column) {
                if (array_key_exists($inputKey, $info)) {
                    $updates[$column] = $info[$inputKey];
                }
            }
            if (array_key_exists('gender', $info)) {
                $updates['gender'] = self::GENDER_TO_DB[$info['gender']] ?? $info['gender'];
            }
        }

        if (isset($payload['program_choice'])) {
            $choice = $payload['program_choice'];
            if (array_key_exists('first_choice_program_id', $choice)) {
                $updates['program_id'] = $choice['first_choice_program_id'];
            }
            if (array_key_exists('second_choice_program_id', $choice)) {
                $updates['second_choice_program_id'] = $choice['second_choice_program_id'];
            }
            if (array_key_exists('entry_mode', $choice)) {
                $updates['entry_mode'] = self::ENTRY_MODE_TO_DB[$choice['entry_mode']] ?? $choice['entry_mode'];
            }
            if (array_key_exists('jamb_reg_no', $choice)) {
                $updates['jamb_reg_number'] = $choice['jamb_reg_no'];
            }
            if (array_key_exists('jamb_score', $choice)) {
                $updates['jamb_score'] = $choice['jamb_score'];
            }
        }

        if (isset($payload['custom_fields'])) {
            $updates['custom_fields'] = $this->validateAndBuildCustomFields($payload['custom_fields'], $application->program_id);
        }

        $old = $application->only(array_keys($updates));

        DB::transaction(function () use ($application, $updates, $payload) {
            if (! empty($updates)) {
                $application->update($updates);
            }
            if (array_key_exists('academic_records', $payload)) {
                $this->replaceAcademicRecords($application, $payload['academic_records']);
            }
        });

        $this->audit->log([
            'userId' => $user->id,
            'action' => 'UPDATE',
            'entityType' => 'AdmissionApplication',
            'entityId' => $application->id,
            'oldValues' => $old,
            'newValues' => $application->fresh()->only(array_keys($updates)),
        ]);

        return $application->fresh(['documents', 'academicRecords']);
    }

    /**
     * admission_README.md addendum §3: single Approve/Deny action, callable
     * directly from `pending` (no forced `under_review` hop first).
     */
    public function review(AdmissionApplication $application, User $reviewer, string $status, ?string $denialReason): AdmissionApplication
    {
        $this->assertValidTransition($application->status, $status);
        $previousStatus = $application->status;

        $application->update([
            'status' => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_comments' => $denialReason,
        ]);

        $this->audit->log([
            'userId' => $reviewer->id,
            'action' => match ($status) {
                'approved' => 'APPROVE',
                'denied' => 'REJECT',
                default => 'UPDATE',
            },
            'entityType' => 'AdmissionApplication',
            'entityId' => $application->id,
            'oldValues' => ['status' => $previousStatus],
            'newValues' => ['status' => $status, 'denialReason' => $denialReason],
        ]);
        Log::info('Admission application reviewed', ['reviewerId' => $reviewer->id, 'applicationId' => $application->id, 'from' => $previousStatus, 'to' => $status]);

        try {
            $applicant = User::query()->find($application->user_id);

            if ($applicant instanceof User) {
                $this->notification->send([
                    'userId' => $applicant->id,
                    'channel' => 'IN_APP',
                    'subject' => 'Application Status Updated',
                    'body' => sprintf('Your admission application status has been updated to %s.%s', $status, $denialReason ? ' Reason: ' . $denialReason : ''),
                ], $reviewer);

                $this->sendReviewEmail($application, $applicant, $status, $denialReason, $reviewer);
            }
        } catch (Throwable $e) {
            Log::warning('Application status notification failed', ['applicationId' => $application->id, 'status' => $status, 'error' => $e->getMessage()]);
        }

        return $application;
    }

    /**
     * Real gap found 2026-09-10: review() only ever notified IN_APP,
     * never by email, for either outcome - and specifically for a denial,
     * an in-app notification the applicant may never open is a poor way
     * to deliver the one piece of information (the reason) they most
     * need. Direct subject/body, not template-dependent (same reliability
     * fix as sendOfferEmail() above) - falls back to a template named
     * application_approved_email / application_denied_email if one is
     * ever configured, sends a clear default otherwise so this never
     * silently no-ops.
     */
    private function sendReviewEmail(AdmissionApplication $application, User $applicant, string $status, ?string $denialReason, User $reviewer): void
    {
        if (! in_array($status, ['approved', 'denied'], true)) {
            return;
        }

        $templateName = $status === 'approved' ? 'application_approved_email' : 'application_denied_email';
        $templateId = NotificationTemplate::query()->where('name', $templateName)->value('id');

        [$subject, $body] = $templateId !== null ? ['', ''] : ($status === 'approved'
            ? [
                'Your Admission Application Has Been Approved',
                sprintf(
                    "Good news! Your admission application (%s) has been approved.\n\nLog in to your portal account for next steps.",
                    $application->application_number
                ),
            ]
            : [
                'Update on Your Admission Application',
                sprintf(
                    "We regret to inform you that your admission application (%s) was not successful.\n\nReason: %s\n\nIf you have questions about this decision, please contact the admissions office.",
                    $application->application_number,
                    $denialReason ?: 'Not specified.'
                ),
            ]);

        $this->notification->send([
            'userId' => $applicant->id,
            'templateId' => $templateId,
            'subject' => $subject,
            'body' => $body,
            'channel' => 'EMAIL',
            'variables' => [
                'applicationNumber' => $application->application_number,
                'status' => $status,
                'denialReason' => $denialReason,
            ],
        ], $reviewer);
    }

    /**
     * admission_README.md addendum §5 — POST .../documents (add).
     */
    public function addDocument(AdmissionApplication $application, User $user, UploadedFile $file, string $type): ApplicationDocument
    {
        abort_unless($application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You may only add documents to your own application.');
        abort_unless($application->status === 'pending', Response::HTTP_BAD_REQUEST, 'Only applications still in pending status may have documents added.');

        $document = $this->storeDocument($application, $file, $type);

        $this->audit->log([
            'userId' => $user->id,
            'action' => 'CREATE',
            'entityType' => 'ApplicationDocument',
            'entityId' => $document->id,
            'newValues' => ['applicationId' => $application->id, 'documentType' => $type],
        ]);

        return $document;
    }

    /**
     * admission_README.md addendum §5 — PATCH .../documents/:docId (replace,
     * same id/type, new file).
     */
    public function replaceDocument(AdmissionApplication $application, User $user, ApplicationDocument $document, UploadedFile $file): ApplicationDocument
    {
        abort_unless($application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You may only replace documents on your own application.');
        abort_unless($application->status === 'pending', Response::HTTP_BAD_REQUEST, 'Only applications still in pending status may have documents replaced.');
        abort_unless($document->application_id === $application->id, Response::HTTP_NOT_FOUND, 'Document not found on this application.');

        $oldPath = $document->file_path;
        $filename = sprintf('%d_%d_%s', $application->user_id, now()->timestamp, $file->getClientOriginalName());
        $path = DocumentStorage::store($file, "admissions/{$application->id}", $filename);

        $document->update([
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_size' => $file->getSize(),
            'mime_type' => $file->getClientMimeType(),
            'uploaded_at' => now(),
        ]);

        DocumentStorage::delete($oldPath);

        $this->audit->log([
            'userId' => $user->id,
            'action' => 'UPDATE',
            'entityType' => 'ApplicationDocument',
            'entityId' => $document->id,
            'newValues' => ['applicationId' => $application->id, 'fileName' => $document->file_name],
        ]);

        return $document->fresh();
    }

    private function assertValidTransition(string $current, string $next): void
    {
        $allowed = [
            'pending' => ['under_review', 'approved', 'denied'],
            'under_review' => ['approved', 'denied'],
        ];

        abort_unless(
            in_array($next, $allowed[$current] ?? [], true),
            Response::HTTP_BAD_REQUEST,
            sprintf('Cannot transition application from %s to %s.', $current, $next)
        );
    }

    public function generateApplicationNumber(): string
    {
        $prefix = 'APP-' . now()->year . '-';

        $last = AdmissionApplication::query()
            ->where('application_number', 'like', $prefix . '%')
            ->orderByDesc('application_number')
            ->value('application_number');

        $nextSeq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $nextSeq, 5, '0', STR_PAD_LEFT);
    }

    private function ensureApplicationFeePaid(User $user): void
    {
        // The fees ahead of the FORM stage in the applicant's own admission
        // sequence (2026-10-29) — see AdmissionStageProgressService.
        if (app(AdmissionStageProgressService::class)->assertFeesPaidBefore($user, 'FORM')) {
            return;
        }

        // No FORM stage in their sequence: the original application-fee check.
        $paid = Invoice::query()
            ->where('user_id', $user->id)
            ->whereHas('feeType', fn($q) => $q->where('name', PaymentService::APPLICATION_FEE))
            ->where('status', 'PAID')
            ->exists();

        abort_unless($paid, Response::HTTP_FORBIDDEN, 'FEE_NOT_PAID: Application fee not paid. Please pay it first.');
    }

    /**
     * One application per applicant. A denied one may be corrected and
     * resubmitted (2026-11-19); one still being reviewed or already
     * approved may not.
     */
    private function ensureNoExistingApplication(User $user): void
    {
        $status = AdmissionApplication::query()->where('user_id', $user->id)->latest('id')->value('status');

        if ($status === null || $status === 'denied') {
            return;
        }

        throw new HttpException(Response::HTTP_CONFLICT, match ($status) {
            'approved' => 'Your application has already been approved. Check your dashboard for the next steps.',
            default => 'Your application has been submitted and is being reviewed. You can submit again only if it is not successful.',
        });
    }

    /**
     * Creates the application, or - for an applicant whose application was
     * denied - saves the corrected one over it (2026-11-19). The application
     * number stays the same; the earlier submission (answers, documents,
     * denial reason) is kept in previous_submissions, and the review is
     * cleared so it goes back to the admins as pending.
     *
     * @param array<string, mixed> $attributes
     */
    private function saveApplication(User $user, array $attributes): AdmissionApplication
    {
        $previous = AdmissionApplication::query()->where('user_id', $user->id)->where('status', 'denied')->latest('id')->lockForUpdate()->first();
        if ($previous === null) {
            return AdmissionApplication::query()->create(array_merge([
                'user_id' => $user->id,
                'application_number' => $this->generateApplicationNumber(),
            ], $attributes));
        }

        $previous->loadMissing('documents');
        $history = $previous->previous_submissions ?? [];
        $history[] = [
            'submittedAt' => optional($previous->resubmitted_at ?? $previous->created_at)?->toISOString(),
            'deniedAt' => optional($previous->reviewed_at)?->toISOString(),
            'deniedBy' => $previous->reviewed_by,
            'reason' => $previous->review_comments,
            'programId' => $previous->program_id,
            'form' => $previous->form_snapshot,
            'documents' => $previous->documents->map(fn (ApplicationDocument $d) => [
                'type' => $d->document_type, 'name' => $d->file_name, 'url' => $this->urlFor($d), 'filePath' => $d->file_path,
            ])->values()->all(),
        ];
        // The new submission brings its own documents; the old rows are kept in the history above.
        ApplicationDocument::query()->where('application_id', $previous->id)->delete();

        $previous->forceFill(array_merge($attributes, [
            'status' => 'pending',
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_comments' => null,
            'previous_submissions' => $history,
            'resubmission_count' => (int) $previous->resubmission_count + 1,
            'resubmitted_at' => now(),
        ]))->save();

        app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
            "resubmitted|{$previous->id}|{$previous->resubmission_count}",
            "Application resubmitted: {$previous->application_number}",
            trim("{$previous->first_name} {$previous->last_name}") . " corrected and resubmitted application {$previous->application_number} after it was denied" . ($history[count($history) - 1]['reason'] ? " (reason given: {$history[count($history) - 1]['reason']})" : '') . ".\nIt is pending review again under Review Applications.",
        );

        return $previous;
    }

    /**
     * admission_module_missing_admission_cycle_feature.md §"Enforcement" —
     * the actual point of the AdmissionCycle feature. Checks, in order:
     * (1) an OPEN cycle exists for this session, (2) the application
     * window hasn't closed (or late applications are explicitly allowed
     * for this cycle), (3) the cycle's maxApplications cap (0 =
     * unlimited) isn't already met, (4) age requirements for this
     * program — or the cycle's applies-to-every-program requirement, if
     * no program-specific one exists — are satisfied.
     *
     * Late-application BILLING (actually charging lateApplicationFee) is
     * deliberately not implemented here — the spec explicitly leaves that
     * mechanism to a later design pass, since the frontend has no UI for
     * it yet. This only gates whether the application is accepted at all.
     *
     * @param array<string, mixed> $payload
     */
    private function ensureAdmissionCycleAllows(array $payload): void
    {
        $sessionId = $payload['sessionId'];
        $programId = $payload['programId'];

        $cycle = AdmissionCycle::query()->where('session_id', $sessionId)->where('status', 'OPEN')->first();
        abort_if($cycle === null, Response::HTTP_FORBIDDEN, 'Admissions are not currently open for this session.');

        if ($cycle->application_end_date !== null && now()->greaterThan($cycle->application_end_date)) {
            abort_unless($cycle->late_application_allowed, Response::HTTP_FORBIDDEN, 'The application deadline for this session has passed.');
        }

        if ($cycle->max_applications > 0) {
            $count = AdmissionApplication::query()->where('session_id', $sessionId)->count();
            abort_if($count >= $cycle->max_applications, Response::HTTP_FORBIDDEN, 'This session has reached its application capacity.');
        }

        // Program-specific requirement takes precedence over the
        // applies-to-every-program one (program_id IS NULL sorts last).
        $requirement = AdmissionCycleRequirement::query()
            ->where('admission_cycle_id', $cycle->id)
            ->where(fn($q) => $q->where('program_id', $programId)->orWhereNull('program_id'))
            ->orderByRaw('program_id IS NULL')
            ->first();

        if ($requirement !== null && !empty($payload['dob'])) {
            $age = Carbon::parse($payload['dob'])->age;

            if ($requirement->min_age > 0 && $age < $requirement->min_age) {
                throw new HttpException(Response::HTTP_BAD_REQUEST, "Applicant does not meet the minimum age requirement ({$requirement->min_age}) for this program.");
            }
            if ($requirement->max_age > 0 && $age > $requirement->max_age) {
                throw new HttpException(Response::HTTP_BAD_REQUEST, "Applicant exceeds the maximum age requirement ({$requirement->max_age}) for this program.");
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>>|null $records
     */
    private function replaceAcademicRecords(AdmissionApplication $application, ?array $records): void
    {
        if ($records === null) {
            return;
        }

        $application->academicRecords()->delete();

        foreach ($records as $record) {
            ApplicationAcademicRecord::query()->create([
                'application_id' => $application->id,
                'institution' => $record['institution'],
                'qualification' => $record['qualification'],
                'year_obtained' => $record['year_obtained'],
                'grade' => $record['grade'],
                'certificate_url' => $record['certificate_url'] ?? null,
            ]);
        }
    }

    /**
     * Multi-Program Platform §B — validates submitted custom field values
     * against whichever AdmissionFormField defs resolved for this
     * application's program (via AdmissionStepService::resolveEffective(),
     * the same merge logic GET /admissions/config/steps/effective uses),
     * then returns only the recognized keys — client-supplied keys with no
     * matching field def are silently dropped, not stored. The frontend
     * validates client-side first (against the same resolved defs) but
     * this is the source of truth, same division of responsibility as
     * every other section of this form (personal_info, program_choice).
     *
     * @param array<string, mixed> $submitted
     * @return array<string, mixed>|null null when the program has no custom fields at all
     */
    private function validateAndBuildCustomFields(array $submitted, int $programId): ?array
    {
        // A23 — explicit, same reasoning as ApplicationFormResolver::resolve().
        $majorProgramId = Program::query()->where('id', $programId)->value('major_program_id');
        $resolvedSteps = $this->steps->resolveEffective('FORM', $programId, $majorProgramId);
        $resolvedSteps->load(['fields' => fn($q) => $q->where('is_active', true)->where('parent_field_id', null)->orderBy('order')]);
        // Dynamic Admission (added 2026-09-14) seeded real AdmissionFormField
        // rows onto the institution-wide FORM steps for the first time —
        // previously this always resolved to zero fields, so every
        // submission through the OLD flat-key path (this method's only
        // caller) silently skipped it. Bound fields (systemKey set) are
        // the old path's own hardcoded columns (stateOfOrigin, dob, etc.)
        // — validating them AGAIN here as if they were unbound custom
        // fields the caller must also submit via customFields[key] would
        // have made every field the old path already asks for directly
        // also "required" a second time under a key nothing sends.
        // Confirmed as a real regression via a direct submit() test
        // before this filter was added. Only genuinely unbound fields
        // belong to the custom-fields mechanism.
        $fieldDefs = $resolvedSteps->flatMap(fn($step) => $step->fields)->filter(fn($field) => $field->system_key === null);

        if ($fieldDefs->isEmpty()) {
            return null;
        }

        $result = [];

        foreach ($fieldDefs as $field) {
            $value = $submitted[$field->key] ?? null;

            abort_if(
                $field->is_required && ($value === null || $value === ''),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                "The field '{$field->label}' is required."
            );

            if ($value === null) {
                continue;
            }

            $rules = $field->validation ?? [];
            if (in_array($field->type, ['TEXT', 'TEXTAREA', 'NUMBER'], true)) {
                if (isset($rules['min']) && (is_numeric($value) ? (float) $value : strlen((string) $value)) < $rules['min']) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The field '{$field->label}' is below the minimum.");
                }
                if (isset($rules['max']) && (is_numeric($value) ? (float) $value : strlen((string) $value)) > $rules['max']) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The field '{$field->label}' exceeds the maximum.");
                }
                if (isset($rules['pattern']) && ! preg_match('#' . $rules['pattern'] . '#', (string) $value)) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The field '{$field->label}' is not in the expected format.");
                }
            } elseif ($field->type === 'DATE') {
                if (isset($rules['minDate']) && $value < $rules['minDate']) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The field '{$field->label}' is before the minimum date.");
                }
                if (isset($rules['maxDate']) && $value > $rules['maxDate']) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The field '{$field->label}' is after the maximum date.");
                }
            }

            $result[$field->key] = $value;
        }

        return $result === [] ? null : $result;
    }

    /**
     * @param array<string, mixed> $payload
     */
    /**
     * A real submission attaches 4-8 documents. Uploading them one at a
     * time (the old behavior) meant this method's wall-clock time was the
     * SUM of every Cloudinary round-trip - confirmed in production
     * (2026-09-03) to blow past the frontend's 10s request timeout.
     * Gathering every file first and uploading via
     * DocumentStorage::storeMany() (concurrent) instead cuts that to
     * roughly the slowest single upload.
     */
    private function storeDocuments(AdmissionApplication $application, array $payload): void
    {
        $singleFileFields = [
            'passport' => 'passport',
            'first_school_leaving' => 'first_school_leaving',
            'o_level' => 'o_level',
            'first_sitting_result' => 'first_sitting_result',
            'second_sitting_result' => 'second_sitting_result',
        ];

        $pending = [];

        foreach ($singleFileFields as $field => $documentType) {
            $file = $payload[$field] ?? null;

            if ($file instanceof UploadedFile) {
                $pending[$field] = [$file, $documentType];
            }
        }

        $others = $payload['other_documents'] ?? [];

        foreach (is_array($others) ? $others : [] as $index => $file) {
            if ($file instanceof UploadedFile) {
                $pending["other_{$index}"] = [$file, 'other'];
            }
        }

        if ($pending === []) {
            return;
        }

        $uploads = [];
        foreach ($pending as $key => [$file, $documentType]) {
            $uploads[$key] = [$file, "admissions/{$application->id}", $this->documentFilename($application, $file, $key)];
        }

        $paths = DocumentStorage::storeMany($uploads);

        foreach ($pending as $key => [$file, $documentType]) {
            ApplicationDocument::query()->create([
                'application_id' => $application->id,
                'document_type' => $documentType,
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $paths[$key],
                'file_size' => $file->getSize(),
                'mime_type' => $file->getClientMimeType(),
                'uploaded_at' => now(),
                'created_at' => now(),
            ]);
        }
    }

    /**
     * $key is folded in because storeDocuments() now generates every
     * filename in one tight loop before any upload happens - without it,
     * two fields uploaded in the same second with the same original client
     * filename would collide (the old sequential code avoided this only
     * incidentally, since each upload's own latency spaced the timestamps
     * out).
     */
    private function documentFilename(AdmissionApplication $application, UploadedFile $file, string $key): string
    {
        return sprintf('%d_%d_%s_%s', $application->user_id, now()->timestamp, $key, $file->getClientOriginalName());
    }

    /**
     * addDocument()'s single-file path (adding one document after
     * submission) - only ever one upload at a time, so no batching win to
     * chase here, unlike storeDocuments() above.
     */
    private function storeDocument(AdmissionApplication $application, UploadedFile $file, string $documentType): ApplicationDocument
    {
        $path = DocumentStorage::store($file, "admissions/{$application->id}", $this->documentFilename($application, $file, $documentType));

        return ApplicationDocument::query()->create([
            'application_id' => $application->id,
            'document_type' => $documentType,
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_size' => $file->getSize(),
            'mime_type' => $file->getClientMimeType(),
            'uploaded_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * THE URL TO GIVE THE FRONTEND for this document — real, permanent
     * Cloudinary URL once DOCUMENTS_DISK=cloudinary (no auth header
     * needed), otherwise this app's own authenticated download route
     * (requireStaffOrSelf-equivalent check, same as everywhere else on
     * this application). See DocumentStorage's class doc.
     */
    public function urlFor(ApplicationDocument $document): string
    {
        return DocumentStorage::urlFor($document->file_path, route('admissions.applications.documents.download', [
            'applicationId' => $document->application_id,
            'docId' => $document->id,
        ]));
    }
}
