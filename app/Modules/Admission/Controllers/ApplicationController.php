<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\ApplicationAcademicRecord;
use App\Models\Document\ApplicationDocument;
use App\Models\User;
use App\Modules\Admission\Requests\AddApplicationDocumentRequest;
use App\Modules\Admission\Requests\BulkReviewRequest;
use App\Modules\Admission\Requests\CreateApplicationRequest;
use App\Modules\Admission\Requests\ListApplicationsRequest;
use App\Modules\Admission\Requests\ReplaceApplicationDocumentRequest;
use App\Modules\Admission\Requests\ReviewApplicationRequest;
use App\Modules\Admission\Requests\UpdateApplicationRequest;
use App\Modules\Admission\Services\ApplicationService;
use App\Modules\Document\Services\DocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * admission_README.md. Admission application CRUD, review, and the nested
 * ApplicationDocument sub-resource (passport photo, O-level result, etc.).
 *
 * TO RETRIEVE A DOCUMENT'S URL (frontend or manual testing): every
 * serializer below (serializeCreated/serialize/serializeDocument/
 * serializeDocumentNested) already puts a real, fetchable URL on each
 * document — 'url' or 'downloadUrl' depending on the shape — via
 * ApplicationService::urlFor(). Never read a document's raw file_path
 * directly, it's an internal storage key, not a URL.
 */
class ApplicationController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly ApplicationService $applications)
    {
    }

    public function index(ListApplicationsRequest $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $payload = $request->validated();

        $query = AdmissionApplication::query()->with(['documents', 'academicRecords', 'session', 'program', 'secondChoiceProgram', 'admission']);
        $query = $this->applyMajorProgramScope($query, $staff, 'program', $request);

        if (! empty($payload['sessionId'])) {
            $query->where('session_id', $payload['sessionId']);
        }
        if (! empty($payload['programId'])) {
            $query->where('program_id', $payload['programId']);
        }
        if (! empty($payload['status'])) {
            $query->where('status', $payload['status']);
        }

        $paginator = $query->orderByDesc('id')->paginate($payload['limit'] ?? 15);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(AdmissionApplication $a) => $this->serialize($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $application = AdmissionApplication::query()
            ->with(['documents', 'academicRecords', 'session', 'program', 'secondChoiceProgram', 'admission'])
            ->where('user_id', $user->id)
            ->first();

        abort_if($application === null, Response::HTTP_NOT_FOUND, 'No application found for this user.');

        return response()->json(['data' => $this->serialize($application)]);
    }

    public function track(string $applicationNumber): JsonResponse
    {
        $application = AdmissionApplication::query()->where('application_number', $applicationNumber)->first();

        abort_if($application === null, Response::HTTP_NOT_FOUND, 'Application not found.');

        return response()->json([
            'data' => [
                'applicationNumber' => $application->application_number,
                'status' => $application->status,
            ],
        ]);
    }

    public function show(Request $request, AdmissionApplication $application): JsonResponse
    {
        $user = $this->requireStaffOrSelf($request, $application);
        $application->load(['documents', 'academicRecords', 'session', 'program', 'secondChoiceProgram', 'admission']);
        // Self-access (the applicant themselves) is exempt — scoping only
        // restricts staff visibility across applicants, never an
        // applicant's own record.
        if ($user->id !== $application->user_id) {
            $this->assertMajorProgramInScope($user, $application->program?->major_program_id);
        }

        return response()->json(['data' => $this->serialize($application)]);
    }

    public function store(CreateApplicationRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $application = $this->applications->submit($user, $request->validated());

        return response()->json(['data' => $this->serializeCreated($application)], Response::HTTP_CREATED);
    }

    public function update(UpdateApplicationRequest $request, AdmissionApplication $application): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $updated = $this->applications->update($application, $user, $request->validated());

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function review(ReviewApplicationRequest $request, AdmissionApplication $application): JsonResponse
    {
        $reviewer = $this->requireStaff($request);
        // Bug fixed 2026-09-16, direct product instruction: index()/show()
        // already enforced major-program scope (a scoped admin can't LIST
        // or directly GET an out-of-scope application), but review() —
        // the actual accept/deny action — never checked it at all. A
        // Foundational-scoped admin could still approve or reject a
        // Part-Time or Certificate application by hitting this endpoint
        // with its id directly, bypassing the list-level filtering
        // entirely. Same assertMajorProgramInScope() show() already uses.
        $this->assertMajorProgramInScope($reviewer, $application->program?->major_program_id);
        $payload = $request->validated();

        $updated = $this->applications->review($application, $reviewer, $payload['status'], $payload['denial_reason'] ?? null);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    /**
     * An admin emails the applicant about their application, e.g. what is
     * missing (2026-11-19). Sent by email and kept in the applicant's portal
     * notifications; the reply comes back with whether the email went out.
     */
    public function email(Request $request, AdmissionApplication $application): JsonResponse
    {
        $actor = $this->requireStaff($request);
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'message' => ['required', 'string', 'min:5', 'max:5000'],
        ]);
        $sender = trim("{$actor->first_name} {$actor->last_name}") ?: 'Admissions Office';
        $application->loadMissing('program.majorProgram');
        $admissionsName = $application->program?->majorProgram?->name ?? 'Institute of Management and Technology';
        $body = sprintf(
            "Dear %s,\n\n%s\n\nApplication number: %s\n\nRegards,\n%s\nAdmissions, %s",
            trim("{$application->first_name} {$application->last_name}") ?: 'Applicant',
            trim($data['message']),
            $application->application_number,
            $sender,
            $admissionsName,
        );
        $notifications = app(\App\Modules\Notification\Services\NotificationService::class);
        $email = $notifications->send(['userId' => $application->user_id, 'channel' => 'EMAIL', 'subject' => $data['subject'], 'body' => $body], $actor);
        try {
            $notifications->send(['userId' => $application->user_id, 'channel' => 'IN_APP', 'subject' => $data['subject'], 'body' => $body], $actor);
        } catch (\Throwable) {
        }
        app(\App\Modules\Audit\Services\AuditService::class)->log([
            'userId' => $actor->id, 'action' => 'EMAIL_APPLICANT', 'entityType' => 'AdmissionApplication', 'entityId' => $application->id,
            'newValues' => ['subject' => $data['subject'], 'message' => $data['message'], 'status' => $email->status, 'notificationId' => $email->id],
        ]);

        $sent = $email->status === 'SENT';

        return response()->json([
            'data' => ['sent' => $sent, 'status' => $email->status, 'failureReason' => $email->failure_reason, 'to' => $application->user?->email ?? $application->email],
            'message' => $sent ? 'Email sent to the applicant.' : 'The email could not be sent: ' . ($email->failure_reason ?: 'unknown error') . '. The applicant can still see the message in their portal notifications.',
        ], $sent ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY);
    }

    /** Emails admins sent to this applicant, newest first. */
    public function emails(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->requireStaff($request);
        $rows = \Illuminate\Support\Facades\DB::table('audit_logs as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.entity_type', 'AdmissionApplication')->where('l.entity_id', $application->id)->where('l.action', 'EMAIL_APPLICANT')
            ->orderByDesc('l.id')->limit(50)->get(['l.id', 'l.new_values', 'l.created_at', 'u.first_name', 'u.last_name']);

        return response()->json(['data' => $rows->map(function ($r) {
            $v = json_decode((string) $r->new_values, true) ?: [];

            return [
                'id' => (int) $r->id,
                'subject' => $v['subject'] ?? '',
                'message' => $v['message'] ?? '',
                'status' => $v['status'] ?? null,
                'by' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null,
                'at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
            ];
        })->all()]);
    }

    public function bulkReview(BulkReviewRequest $request): JsonResponse
    {
        $reviewer = $this->requireAdmin($request);
        $payload = $request->validated();

        $results = [];
        foreach ($payload['applicationIds'] as $id) {
            $application = AdmissionApplication::query()->find($id);

            try {
                // Same gap as review() above, same fix — checked per item
                // since a single bulk request can span applications under
                // different major programs. An out-of-scope id reports as
                // a failed item in the results (caught below), not a
                // whole-request 403, consistent with how a not-found id
                // already behaves here.
                $this->assertMajorProgramInScope($reviewer, $application?->program?->major_program_id);
                $updated = $this->applications->review($application, $reviewer, $payload['status'], $payload['denial_reason'] ?? null);
                $results[] = ['id' => $id, 'success' => true, 'status' => $updated->status];
            } catch (\Throwable $e) {
                $results[] = ['id' => $id, 'success' => false, 'error' => $e->getMessage()];
            }
        }

        return response()->json(['data' => $results]);
    }

    public function documents(Request $request, int $applicationId): JsonResponse
    {
        $this->requireStaff($request);

        $documents = ApplicationDocument::query()->where('application_id', $applicationId)->get();

        return response()->json([
            'data' => $documents->map(fn(ApplicationDocument $d) => $this->serializeDocument($d))->values()->all(),
        ]);
    }

    public function addDocument(AddApplicationDocumentRequest $request, int $applicationId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $application = AdmissionApplication::query()->findOrFail($applicationId);

        $document = $this->applications->addDocument($application, $user, $request->file('file'), $request->validated('type'));

        return response()->json(['data' => $this->serializeDocumentNested($document)], Response::HTTP_CREATED);
    }

    public function replaceDocument(ReplaceApplicationDocumentRequest $request, int $applicationId, int $docId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $application = AdmissionApplication::query()->findOrFail($applicationId);
        $document = ApplicationDocument::query()
            ->where('application_id', $applicationId)
            ->where('id', $docId)
            ->firstOrFail();

        $updated = $this->applications->replaceDocument($application, $user, $document, $request->file('file'));

        return response()->json(['data' => $this->serializeDocumentNested($updated)]);
    }

    public function destroyDocument(Request $request, int $applicationId, int $docId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $application = AdmissionApplication::query()->findOrFail($applicationId);

        abort_unless($application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'You may only delete documents on your own application.');

        $document = ApplicationDocument::query()
            ->where('application_id', $applicationId)
            ->where('id', $docId)
            ->firstOrFail();

        DocumentStorage::delete($document->file_path);
        $document->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Previously missing entirely — ApplicationController exposed document
     * metadata (documents()/serializeDocument()) but no route ever
     * returned the file's actual bytes, and serializeDocumentNested()'s
     * 'url' field was the raw internal storage key, not a fetchable URL.
     *
     * Rarely actually hit once Cloudinary is active — ApplicationService::
     * urlFor() (used by every document serializer below) already hands the
     * frontend the real Cloudinary URL directly. Still needed for
     * 'local'-disk rows (no public URL of their own), and as a safety net:
     * a Cloudinary-stored file_path is already a full URL, so redirect
     * straight to it rather than treating a URL as a local path.
     */
    public function downloadDocument(Request $request, int $applicationId, int $docId): \Symfony\Component\HttpFoundation\StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        $application = AdmissionApplication::query()->findOrFail($applicationId);
        $this->requireStaffOrSelf($request, $application);

        $document = ApplicationDocument::query()
            ->where('application_id', $applicationId)
            ->where('id', $docId)
            ->firstOrFail();

        if (DocumentStorage::isUrl($document->file_path)) {
            return redirect()->away($document->file_path);
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($document->file_path), Response::HTTP_NOT_FOUND, 'File not found.');

        return $disk->download($document->file_path, $document->file_name);
    }

    private function serializeCreated(AdmissionApplication $a): array
    {
        return [
            'id' => $a->id,
            'applicationNumber' => $a->application_number,
            'status' => $a->status,
            'gender' => $a->gender,
            'dob' => optional($a->date_of_birth)?->toDateString(),
            'lga' => $a->lga_of_origin,
            'hometown' => $a->hometown,
            'studyMode' => $a->study_mode,
            'startTerm' => $a->start_term,
            'documents' => $a->documents->map(fn(ApplicationDocument $d) => [
                'id' => $d->id,
                'documentType' => $d->document_type,
                'fileName' => $d->file_name,
                'fileSize' => $d->file_size,
                'url' => $this->applications->urlFor($d),
            ])->values()->all(),
            'createdAt' => optional($a->created_at)?->toISOString(),
        ];
    }

    /**
     * admission_README.md addendum §1 — the nested AdmissionApplication
     * contract used by GET list/show/my, PATCH update, and PATCH review.
     */
    private function serialize(AdmissionApplication $a): array
    {
        $passport = $a->documents->firstWhere('document_type', 'passport');
        $oldPortal = $this->oldPortalDocuments($a);
        $oldPassport = collect($oldPortal)->firstWhere('type', 'passport');

        return [
            'id' => (string) $a->id,
            'applicant_id' => (string) $a->user_id,
            'admission_cycle_id' => (string) $a->session_id,
            'session' => $a->session->name ?? null,
            // A28: resolved from the first-choice program, so a client can hide out-of-scope actions without a lookup per row.
            'major_program_id' => $a->program?->major_program_id,
            'majorProgramId' => $a->program?->major_program_id,
            'status' => $a->status,
            'personal_info' => [
                'first_name' => $a->first_name,
                'last_name' => $a->last_name,
                'middle_name' => $a->middle_name,
                'date_of_birth' => optional($a->date_of_birth)?->toDateString(),
                'gender' => strtolower((string) $a->gender),
                'nationality' => $a->nationality,
                'state_of_origin' => $a->state_of_origin,
                'lga' => $a->lga_of_origin,
                'phone' => $a->phone_number,
                'email' => $a->email,
                'address' => $a->contact_address,
                'passport_url' => $passport !== null ? $this->applications->urlFor($passport) : ($oldPassport['url'] ?? null),
            ],
            'academic_records' => $a->academicRecords->map(fn(ApplicationAcademicRecord $r) => [
                'institution' => $r->institution,
                'qualification' => $r->qualification,
                'year_obtained' => $r->year_obtained,
                'grade' => $r->grade,
                'certificate_url' => $r->certificate_url,
            ])->values()->all(),
            'program_choice' => [
                'first_choice_program_id' => (string) $a->program_id,
                'first_choice_program_name' => $a->program->name ?? null,
                'second_choice_program_id' => $a->second_choice_program_id !== null ? (string) $a->second_choice_program_id : null,
                'second_choice_program_name' => $a->secondChoiceProgram->name ?? null,
                'entry_mode' => strtolower($a->entry_mode),
                'jamb_reg_no' => $a->jamb_reg_number,
                'jamb_score' => $a->jamb_score,
            ],
            'admission' => $a->admission !== null ? [
                'id' => $a->admission->id,
                'admissionNumber' => $a->admission->admission_number,
                'programId' => $a->admission->program_id,
                'levelId' => $a->admission->level_id,
                // B30 item 19 (2026-09-29) — CERTIFICATE offers use a
                // cohort instead of a level; already serialized on the
                // standalone AdmissionController but missing here.
                'cohortId' => $a->admission->cohort_id,
                'sessionId' => $a->admission->session_id,
                'admissionDate' => optional($a->admission->admission_date)?->toDateString(),
                'admissionType' => $a->admission->admission_type,
                'status' => $a->admission->status,
                'expiryDate' => optional($a->admission->expiry_date)?->toDateString(),
            ] : null,
            'documents' => array_merge($a->documents->map(fn(ApplicationDocument $d) => $this->serializeDocumentNested($d))->values()->all(), $oldPortal),
            'custom_fields' => $a->custom_fields,
            // Dynamic Admission, API_CONTRACTS.md §3.6 — built from
            // form_snapshot, so it always matches what the applicant was
            // actually asked, independent of later config changes. Null
            // for an application submitted through the old flat-key path
            // (no snapshot exists) — not lazily backfilled here, since
            // this app never seeded FORM fields until 2026-09-14 and a
            // synthesized snapshot for an old submission would just be
            // reconstructing custom_fields under a new name for no real
            // benefit.
            'form' => $a->form_snapshot,
            // Every stored column, grouped (2026-11-19), so the admin sees the
            // whole application whatever the form looked like.
            'details' => $this->fullDetails($a),
            // Resubmission after a denial (2026-11-19): how many times, and each earlier submission with its denial reason.
            'resubmission_count' => (int) ($a->resubmission_count ?? 0),
            'resubmitted_at' => optional($a->resubmitted_at)?->toISOString(),
            'previous_submissions' => $this->previousSubmissions($a),
            'submitted_at' => optional($a->created_at)?->toISOString(),
            'reviewed_at' => optional($a->reviewed_at)?->toISOString(),
            'reviewed_by' => $a->reviewed_by !== null ? (string) $a->reviewed_by : null,
            'denial_reason' => $a->status === 'denied' ? $a->review_comments : null,
            'created_at' => optional($a->created_at)?->toISOString(),
            'updated_at' => optional($a->updated_at)?->toISOString(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function previousSubmissions(AdmissionApplication $a): array
    {
        $rows = is_array($a->previous_submissions) ? $a->previous_submissions : [];
        $names = User::query()->whereIn('id', array_filter(array_column($rows, 'deniedBy')))->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => trim("{$u->first_name} {$u->last_name}")]);

        return array_map(fn (array $r) => [
            'submitted_at' => $r['submittedAt'] ?? null,
            'denied_at' => $r['deniedAt'] ?? null,
            'denied_by' => isset($r['deniedBy']) ? ($names[$r['deniedBy']] ?? null) : null,
            'denial_reason' => $r['reason'] ?? null,
            'form' => $r['form'] ?? null,
            'documents' => array_map(fn ($d) => ['name' => $d['name'] ?? '', 'type' => $d['type'] ?? '', 'url' => DocumentStorage::isUrl((string) ($d['filePath'] ?? '')) ? $d['filePath'] : null], $r['documents'] ?? []),
        ], array_reverse($rows));
    }

    /**
     * Applicants imported from the old portal (2026-11-19): their passport and
     * documents were kept only as links in custom_fields, so the review page
     * showed no photo and no documents. Every link found there is listed.
     *
     * @return list<array{id: string, name: string, type: string, url: string, uploaded_at: ?string}>
     */
    private function oldPortalDocuments(AdmissionApplication $a): array
    {
        $fields = is_array($a->custom_fields) ? $a->custom_fields : [];
        $labels = ['passport' => 'passport', 'firstSittingResult' => 'firstSittingResult', 'secondSittingResult' => 'secondSittingResult', 'otherDocuments' => 'other', 'degreeTranscript' => 'degreeTranscript'];
        $docs = [];
        foreach ($labels as $key => $type) {
            $value = $fields[$key] ?? null;
            if (is_string($value) && str_starts_with(trim($value), '[')) {
                $value = json_decode($value, true) ?? $value;
            }
            foreach ((array) $value as $i => $item) {
                $url = is_array($item) ? ($item['url'] ?? $item['secure_url'] ?? $item['path'] ?? null) : $item;
                if (! is_string($url) || ! DocumentStorage::isUrl(trim($url))) {
                    continue;
                }
                $url = trim($url);
                $docs[] = [
                    'id' => "old-$key-$i",
                    'name' => (basename((string) parse_url($url, PHP_URL_PATH)) ?: $key) . ' (old portal)',
                    'type' => $type,
                    'url' => $url,
                    'uploaded_at' => optional($a->created_at)?->toISOString(),
                ];
            }
        }

        return $docs;
    }

    /** @return list<array{title: string, fields: list<array{label: string, value: string}>}> */
    private function fullDetails(AdmissionApplication $a): array
    {
        $groups = [
            'Application' => ['application_number' => 'Application number', 'status' => 'Status', 'entry_mode' => 'Entry mode', 'student_type' => 'Student type', 'study_mode' => 'Study mode', 'mode_of_study' => 'Mode of study', 'start_term' => 'Start term', 'agreed_to_terms' => 'Agreed to terms', 'created_at' => 'Submitted', 'resubmitted_at' => 'Resubmitted'],
            'Personal' => ['first_name' => 'First name', 'middle_name' => 'Middle name', 'last_name' => 'Last name', 'date_of_birth' => 'Date of birth', 'gender' => 'Gender', 'marital_status' => 'Marital status', 'religion' => 'Religion', 'blood_group' => 'Blood group', 'genotype' => 'Genotype', 'nationality' => 'Nationality', 'state_of_origin' => 'State of origin', 'lga_of_origin' => 'LGA', 'hometown' => 'Hometown', 'hometown_address' => 'Hometown address', 'has_disability' => 'Has a disability', 'disability' => 'Disability'],
            'Contact' => ['email' => 'Email', 'phone_number' => 'Phone', 'contact_address' => 'Contact address', 'permanent_address' => 'Permanent address'],
            'Next of kin' => ['next_of_kin_name' => 'Name', 'next_of_kin_relationship' => 'Relationship', 'next_of_kin_phone_number' => 'Phone', 'next_of_kin_alt_phone' => 'Other phone', 'next_of_kin_email' => 'Email', 'next_of_kin_address' => 'Address', 'next_of_kin_occupation' => 'Occupation', 'next_of_kin_workplace' => 'Workplace', 'is_next_of_kin_primary_contact' => 'Primary contact'],
            'Guardian' => ['guardian_name' => 'Name', 'guardian_phone' => 'Phone', 'guardian_email' => 'Email', 'guardian_address' => 'Address'],
            'Sponsor' => ['has_sponsor' => 'Has a sponsor', 'sponsor_name' => 'Name', 'sponsor_relationship' => 'Relationship', 'sponsor_phone_number' => 'Phone', 'sponsor_email' => 'Email', 'sponsor_contact_address' => 'Address'],
            'Qualifications and exams' => ['jamb_reg_number' => 'JAMB reg. no.', 'jamb_score' => 'JAMB score', 'previous_school' => 'Previous school', 'previous_qualification' => 'Previous qualification', 'qualifications' => 'Qualifications', 'awaiting_result' => 'Awaiting result', 'combined_result' => 'Combined result', 'first_sitting_type' => 'First sitting', 'first_sitting_year' => 'First sitting year', 'first_sitting_exam_number' => 'First sitting exam no.', 'second_sitting_type' => 'Second sitting', 'second_sitting_year' => 'Second sitting year', 'second_sitting_exam_number' => 'Second sitting exam no.'],
        ];
        $row = $a->getAttributes();
        $out = [];
        foreach ($groups as $title => $columns) {
            $fields = [];
            foreach ($columns as $column => $label) {
                $value = $this->displayValue($row[$column] ?? null, in_array($column, self::YES_NO, true));
                if ($value !== null) {
                    $fields[] = ['label' => $label, 'value' => $value];
                }
            }
            $fields !== [] && $out[] = ['title' => $title, 'fields' => $fields];
        }

        return $out;
    }

    private const YES_NO = ['agreed_to_terms', 'has_disability', 'is_next_of_kin_primary_contact', 'has_sponsor', 'awaiting_result', 'combined_result'];

    private function displayValue(mixed $value, bool $yesNo = false): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && in_array($value[0], ['[', '{'], true)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $parts = [];
                array_walk_recursive($decoded, function ($v, $k) use (&$parts) {
                    if ($v !== null && $v !== '') {
                        $parts[] = is_int($k) ? (string) $v : str_replace('_', ' ', (string) $k) . ': ' . (is_bool($v) ? ($v ? 'yes' : 'no') : $v);
                    }
                });

                return $parts === [] ? null : implode(' · ', $parts);
            }
        }
        if ($yesNo && in_array($value, [0, 1, '0', '1', true, false], true)) {
            return in_array($value, [1, '1'], true) ? 'Yes' : 'No';
        }

        return (string) $value;
    }

    private function serializeDocument(ApplicationDocument $d): array
    {
        return [
            'id' => $d->id,
            'documentType' => $d->document_type,
            'fileName' => $d->file_name,
            'filePath' => $d->file_path,
            'downloadUrl' => $this->applications->urlFor($d),
            'fileSize' => $d->file_size,
            'mimeType' => $d->mime_type,
            'uploadedAt' => optional($d->uploaded_at)?->toISOString(),
        ];
    }

    /** admission_README.md addendum §1's ApplicantDocument shape. */
    private function serializeDocumentNested(ApplicationDocument $d): array
    {
        return [
            'id' => (string) $d->id,
            'name' => $d->file_name,
            'type' => $d->document_type,
            'url' => $this->applications->urlFor($d),
            'uploaded_at' => optional($d->uploaded_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireStaffOrSelf(Request $request, AdmissionApplication $application): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $application->user_id === $user->id,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this application.'
        );

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
