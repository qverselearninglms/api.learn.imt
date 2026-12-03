<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionCycle;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Payment\Invoice;
use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Admission\Requests\BulkCreateAdmissionRequest;
use App\Modules\Admission\Requests\CreateAdmissionRequest;
use App\Modules\Admission\Requests\ListAdmissionsRequest;
use App\Modules\Admission\Requests\SubmitMajorProgramChoiceRequest;
use App\Modules\Admission\Requests\SubmitProgramChoiceRequest;
use App\Modules\Admission\Services\AdmissionOfferService;
use App\Modules\Admission\Services\AdmissionStageProgressService;
use App\Modules\Admission\Services\ApplicantSessionResolver;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdmissionController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly AdmissionOfferService $offers)
    {
    }

    public function index(ListAdmissionsRequest $request): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $payload = $request->validated();

        $query = Admission::query();

        if (! empty($payload['sessionId'])) {
            $query->where('session_id', $payload['sessionId']);
        }
        if (! empty($payload['programId'])) {
            $query->where('program_id', $payload['programId']);
        }
        if (! empty($payload['status'])) {
            $query->where('status', $payload['status']);
        }

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory,
        // "Admission Offers" — distinct from GET /admissions/applications,
        // which A4 already scoped; this is the offer record itself, never
        // enforced server-side before). Admission belongsTo Program
        // directly, so the relation path is just 'program', unlike the
        // student/clearance/document/hostel-allocation paths above.
        $this->applyMajorProgramScope($query, $user, 'program', $request);

        $paginator = $query->orderByDesc('id')->paginate($payload['limit'] ?? 15);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Admission $a) => $this->serialize($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, Admission $admission): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->serialize($admission)]);
    }

    /**
     * Student Admission Progress spec §3 "New prerequisite": applicants had
     * no way to look up their own admission offer, mirroring how
     * GET /admissions/applications/my already works for applications.
     */
    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        $admission = Admission::query()
            ->whereHas('application', fn($q) => $q->where('user_id', $user->id))
            ->first();

        abort_if($admission === null, Response::HTTP_NOT_FOUND, 'No admission offer found for this user.');

        return response()->json(['data' => $this->serialize($admission)]);
    }

    /**
     * Student Admission Progress spec §3 — GET /admission/student. Aggregate
     * computed server-side from the user's application, admission offer, and
     * per-fee-type invoices; no dedicated table of its own.
     */
    public function studentAggregate(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json(['data' => $this->buildStudentAggregate($user)]);
    }

    /**
     * "Choice Program" step (sandbox/admission/admission_features_workflow.md)
     * — records/updates the caller's pre-application program choice, ahead of
     * an AdmissionApplication existing. Upserts on (user, active session) so
     * an applicant can change their mind before paying. Returns the full,
     * refreshed student aggregate — the frontend treats the response as a
     * complete AdmissionStudent and re-syncs its cache from it directly.
     */
    public function submitProgramChoice(SubmitProgramChoiceRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $payload = $request->validated();

        $existing = AdmissionProgramChoice::currentFor($user->id);
        $program = \App\Models\Academic\Program::find($payload['programId']);

        // A16 — keep the two choices consistent: a program can't be picked
        // outside an already-chosen major program. A program with no major
        // program of its own is always allowed (nothing to conflict with).
        if ($existing?->major_program_id !== null) {
            abort_if(
                $program !== null && $program->major_program_id !== null && (int) $program->major_program_id !== (int) $existing->major_program_id,
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'PROGRAM_OUTSIDE_MAJOR_PROGRAM: This program is not under the already-chosen major program.'
            );
        }

        $sessions = app(ApplicantSessionResolver::class);
        $majorProgramId = $existing?->major_program_id ?? $program?->major_program_id;
        if (isset($payload['academicSessionId'])) {
            $session = AcademicSession::query()->find($payload['academicSessionId']);
            abort_if($session === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'INVALID_ADMISSION_SESSION: The selected academic session is not available.');
            abort_if(
                ! AdmissionCycle::query()->where('session_id', $session->id)->where('status', 'OPEN')->exists(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'NO_OPEN_ADMISSION_CYCLE: The selected academic session has no open admission cycle.'
            );
        } elseif (isset($payload['startTerm'])) {
            $matches = AcademicSession::query()
                ->where('name', $payload['startTerm'])
                ->whereHas('admissionCycles', fn ($query) => $query->where('status', 'OPEN'))
                ->when($majorProgramId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                    ->where('major_program_id', $majorProgramId)
                    ->orWhereNull('major_program_id')))
                ->get();

            if ($majorProgramId !== null) {
                $session = $matches->firstWhere('major_program_id', $majorProgramId)
                    ?? $matches->firstWhere('major_program_id', null);
            } else {
                $session = $matches->count() === 1 ? $matches->first() : null;
            }

            // With no open cycle, the legacy fallback is the applicant's active session.
            if ($session === null) {
                $active = $sessions->sessionFor($user->id, $majorProgramId);
                $session = $active?->name === $payload['startTerm'] ? $active : null;
            }
            abort_if(
                $session === null,
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'INVALID_ADMISSION_SESSION: The selected session is not an open admission session for this programme.'
            );
        } else {
            $session = $sessions->requireSessionFor($user->id, $majorProgramId);
        }

        if (isset($payload['academicSessionId']) || isset($payload['startTerm'])) {
            abort_if(
                isset($payload['startTerm']) && $payload['startTerm'] !== $session->name,
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'SESSION_NAME_MISMATCH: The selected academic session does not match the submitted start term.'
            );
            abort_if(
                $session->major_program_id !== null
                    && (int) $session->major_program_id !== (int) $majorProgramId,
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'SESSION_OUTSIDE_MAJOR_PROGRAM: The selected admission session is not available for this programme.'
            );
        }
        // Direct entry (2026-11-28): only into a programme that has a direct entry level.
        abort_if(
            $payload['entryMode'] === 'DIRECT_ENTRY' && \App\Models\Academic\Program::query()->whereKey($payload['programId'])->value('direct_entry_level_id') === null,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'DIRECT_ENTRY_NOT_OFFERED: This programme does not take direct entry students.'
        );
        $sessions->saveChoice($user->id, $session, [
            'program_id' => $payload['programId'],
            'entry_mode' => $payload['entryMode'],
            'study_mode' => $payload['studyMode'],
        ]);

        return response()->json(['data' => $this->buildStudentAggregate($user)]);
    }

    /**
     * A16, "Backend Work Still Needed" (2026-09-15) — MAJOR_PROGRAM_CHOICE
     * stage, one tier above submitProgramChoice(). Same upsert-by-(user,
     * session) row — major_program_id can be set before program_id exists
     * at all (both are nullable on this table as of this change), and
     * submitProgramChoice() later fills in the rest of the same row.
     *
     * Policy (point 4): changing the major program after a program has
     * already been chosen under a DIFFERENT one is blocked (409) rather
     * than cascade-clearing the program choice — the applicant must
     * explicitly pick a new program under the new major program instead of
     * silently losing their prior choice.
     */
    public function submitMajorProgramChoice(SubmitMajorProgramChoiceRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $payload = $request->validated();

        $existing = AdmissionProgramChoice::currentFor($user->id);

        abort_if(
            $existing?->program?->major_program_id !== null && (int) $existing->program->major_program_id !== (int) $payload['majorProgramId'],
            Response::HTTP_CONFLICT,
            'MAJOR_PROGRAM_CHOICE_LOCKED: A program has already been chosen under a different major program this session. Clear the program choice first.'
        );

        $sessions = app(ApplicantSessionResolver::class);
        $session = $sessions->requireSessionFor($user->id, (int) $payload['majorProgramId']);
        $sessions->saveChoice($user->id, $session, ['major_program_id' => $payload['majorProgramId']]);

        return response()->json(['data' => $this->buildStudentAggregate($user)]);
    }

    private function buildStudentAggregate(User $user): array
    {
        $application = AdmissionApplication::query()
            ->with(['program.department.faculty', 'session'])
            ->where('user_id', $user->id)
            ->first();

        $admission = Admission::query()
            ->whereHas('application', fn($q) => $q->where('user_id', $user->id))
            ->first();

        $invoices = Invoice::query()
            ->where('user_id', $user->id)
            ->whereHas('feeType', fn($q) => $q->whereIn('name', [
                PaymentService::APPLICATION_FEE, PaymentService::ACCEPTANCE_FEE, PaymentService::TUITION_FEE,
            ]))
            ->with('feeType')
            ->get()
            ->keyBy(fn(Invoice $i) => $i->feeType->name);

        // Production 2026-10-28: a major program's own application fee (any
        // name, e.g. set per program on Fee Management) was paid, the stepper
        // moved on, yet this said "Application Fee Not Confirmed" — it only
        // knew fees literally named "Application Fee". Each fee is now read
        // from the applicant's own PAYMENT stage, the exact invoice the
        // stepper and the payment card use; the name lookup is only the
        // fallback for a fee with no stage.
        $stageInvoices = $this->paymentStageInvoices($user);
        $applicationInvoice = array_key_exists('APPLICATION', $stageInvoices) ? $stageInvoices['APPLICATION'] : $invoices->get(PaymentService::APPLICATION_FEE);
        $acceptanceInvoice = array_key_exists('ACCEPTANCE', $stageInvoices) ? $stageInvoices['ACCEPTANCE'] : $invoices->get(PaymentService::ACCEPTANCE_FEE);
        $tuitionInvoice = array_key_exists('TUITION', $stageInvoices) ? $stageInvoices['TUITION'] : $invoices->get(PaymentService::TUITION_FEE);

        // The applicant's own session (2026-10-28) — see ApplicantSessionResolver.
        $programChoice = AdmissionProgramChoice::currentFor($user->id);
        $activeSession = app(ApplicantSessionResolver::class)->sessionFor($user->id);

        // AdmissionStageProgressService::maybeCompleteAdmission() (was
        // PaymentService::onTuitionPaymentVerified()) creates the Student
        // record (and unlocks the dashboard/LMS role) on the FIRST verified
        // payment against the applicant's own terminal stage, deliberate as
        // of 2026-09-01, generalized 2026-09-22. But
        // tuition_payment_status below stays truthfully 'partial' until
        // fully paid (the frontend's balance-due banner needs that to be
        // accurate), so nothing in this response previously told the
        // frontend the account was ALREADY unlocked - the wizard had no
        // way to know to advance past the Tuition Payment step and
        // redirect, even though the backend had already granted access.
        $student = Student::query()->where('user_id', $user->id)->first();

        return [
            'id' => (string) $user->id,
            'name' => trim(($user->first_name ?? $application?->first_name ?? '') . ' ' . ($user->last_name ?? $application?->last_name ?? '')),
            'email' => $user->email,
            'department' => $application?->program?->department?->name,
            'faculty' => $application?->program?->department?->faculty?->name,
            'application_payment_status' => $this->paymentStatus($applicationInvoice),
            'application_status' => $this->applicationStatus($application),
            'admission_status' => $this->admissionStatus($application, $admission),
            'acceptance_payment_status' => $this->paymentStatus($acceptanceInvoice),
            'tuition_payment_status' => $this->paymentStatus($tuitionInvoice),
            'tuition_amount_paid' => (float) ($tuitionInvoice->amount_paid ?? 0),
            // The actual "go to dashboard" signal - true from the first
            // verified tuition payment onward, independent of
            // tuition_payment_status still (correctly) reading 'partial'.
            'has_student_record' => $student !== null,
            'matric_number' => $student?->matric_number,
            'has_applied' => $application !== null,
            'is_admitted' => $admission !== null,
            'session' => $application?->session?->name ?? $activeSession?->name,
            // The session the application form submits into (2026-10-28).
            'session_id' => $application?->session_id ?? $activeSession?->id,
            'offer_expiry_date' => optional($admission?->expiry_date)?->toDateString(),
            // A16 — a choice row can now exist with only major_program_id
            // set (program_id still null), so "the row exists" no longer
            // implies "a program was chosen" the way it did before.
            'has_selected_program' => $programChoice?->program_id !== null,
            'program_id' => $programChoice?->program_id,
            'program_name' => $programChoice?->program?->name,
            // A16 — same nullable shape as program_id/program_name above.
            'major_program_id' => $programChoice?->major_program_id,
            'major_program_name' => $programChoice?->majorProgram?->name ?? $programChoice?->program?->majorProgram?->name,
            'entry_mode' => $programChoice?->entry_mode,
            'study_mode' => $programChoice?->study_mode,
            'start_term' => $programChoice?->program_id !== null ? $activeSession?->name : null,
        ];
    }

    /**
     * Fee category => the invoice of the applicant's first PAYMENT stage for
     * it (null when that stage has no invoice yet). A category with no stage
     * is absent, so the caller falls back to the name lookup.
     *
     * @return array<string, ?Invoice>
     */
    private function paymentStageInvoices(User $user): array
    {
        $byCategory = [];
        foreach (app(AdmissionStageProgressService::class)->resolve($user)['stages'] as $stage) {
            $category = $stage['type'] === 'PAYMENT' ? ($stage['state']['feeCategory'] ?? null) : null;
            if ($category === null || array_key_exists($category, $byCategory)) {
                continue;
            }
            $invoiceId = $stage['state']['invoiceId'] ?? null;
            $byCategory[$category] = $invoiceId !== null ? Invoice::query()->find($invoiceId) : null;
        }

        return $byCategory;
    }

    private function paymentStatus(?Invoice $invoice): string
    {
        if ($invoice === null) {
            return 'unpaid';
        }

        return match ($invoice->status) {
            'PAID' => 'paid',
            'PARTIALLY_PAID' => 'partial',
            'PENDING', 'OVERDUE' => 'pending',
            default => 'unpaid',
        };
    }

    private function applicationStatus(?AdmissionApplication $application): string
    {
        if ($application === null) {
            return 'not_started';
        }

        return $application->status === 'under_review' ? 'under_review' : 'submitted';
    }

    private function admissionStatus(?AdmissionApplication $application, ?Admission $admission): string
    {
        if ($admission !== null) {
            return match ($admission->status) {
                'OFFERED' => 'offered',
                'ACCEPTED' => 'accepted',
                'DECLINED' => 'declined',
                'EXPIRED' => 'expired',
                default => 'pending',
            };
        }

        return $application?->status === 'denied' ? 'rejected' : 'pending';
    }

    public function store(CreateAdmissionRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $admission = $this->offers->createOffer($request->validated(), $admin);

        return response()->json(['data' => $this->serialize($admission)], Response::HTTP_CREATED);
    }

    public function bulkStore(BulkCreateAdmissionRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $results = $this->offers->bulkCreate($request->validated('admissions'), $admin);

        return response()->json([
            'data' => array_map(function (array $r) {
                if ($r['success']) {
                    $r['admission'] = $this->serialize($r['admission']);
                }

                return $r;
            }, $results),
        ], Response::HTTP_CREATED);
    }

    public function accept(Request $request, Admission $admission): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $updated = $this->offers->accept($admission, $user);

        return response()->json([
            'id' => $updated->id,
            'admissionNumber' => $updated->admission_number,
            'status' => $updated->status,
            'message' => 'Admission accepted. Please proceed to pay the acceptance fee.',
        ]);
    }

    public function decline(Request $request, Admission $admission): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $updated = $this->offers->decline($admission, $user);

        return response()->json([
            'id' => $updated->id,
            'admissionNumber' => $updated->admission_number,
            'status' => $updated->status,
        ]);
    }

    private function serialize(Admission $a): array
    {
        return [
            'id' => $a->id,
            'applicationId' => $a->application_id,
            'matricNumber' => $a->matric_number,
            'admissionNumber' => $a->admission_number,
            'programId' => $a->program_id,
            'levelId' => $a->level_id,
            'sessionId' => $a->session_id,
            'cohortId' => $a->cohort_id,
            'admissionDate' => optional($a->admission_date)?->toDateString(),
            'admissionType' => $a->admission_type,
            'status' => $a->status,
            'expiryDate' => optional($a->expiry_date)?->toDateString(),
            'createdAt' => optional($a->created_at)?->toISOString(),
            'updatedAt' => optional($a->updated_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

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
