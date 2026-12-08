<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionCycle;
use App\Models\Admission\AdmissionCycleRequirement;
use App\Models\User;
use App\Modules\Admission\Requests\CreateAdmissionCycleRequest;
use App\Modules\Admission\Requests\CreateAdmissionCycleRequirementRequest;
use App\Modules\Admission\Requests\UpdateAdmissionCycleRequest;
use App\Modules\Admission\Requests\UpdateAdmissionCycleStatusRequest;
use App\Modules\Admission\Services\AdmissionCycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * admission_module_missing_admission_cycle_feature.md. Real backing for
 * opening/closing admissions per academic session — see
 * ApplicationService::submit() for the actual enforcement this feature
 * exists to power.
 */
class AdmissionCycleController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesByMajorProgram;

    public function __construct(private readonly AdmissionCycleService $cycles)
    {
    }

    /** GET /admissions/cycles?sessionId=:id */
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        $includeSession = in_array('session', explode(',', (string) $request->query('include', '')), true);
        $isAdminOrStaff = $user->hasAnyRole(['admin', 'staff']);

        // Applicants may only discover open cycles with their linked session;
        // all management and historical-cycle reads remain staff-only.
        abort_unless(
            $isAdminOrStaff || ($includeSession && $request->query('status') === 'OPEN'),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        $query = AdmissionCycle::query();
        if ($request->filled('sessionId')) {
            $query->where('session_id', $request->integer('sessionId'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($includeSession) {
            // A shared session (major_program_id = null) is a valid fallback
            // for a major-program selection, so include it without widening a
            // caller's explicitly assigned major-program scope.
            // No scope and no ?majorProgramId (null, e.g. an applicant who
            // hasn't picked a major program yet) means every open cycle
            // (2026-12-08): it used to mean shared sessions only, so an
            // applicant saw "Admissions are closed" while the only open
            // cycle was in a major program's own session.
            $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);
            if ($scopeIds !== null) {
                $query->whereHas('session', function ($sessions) use ($scopeIds): void {
                    $sessions->whereNull('major_program_id');
                    if ($scopeIds !== []) {
                        $sessions->orWhereIn('major_program_id', $scopeIds);
                    }
                });
            }
            $cycles = $query->with('session')->orderByDesc('application_start_date')->orderByDesc('id')->get();

            return response()->json([
                'data' => $cycles->map(fn (AdmissionCycle $cycle) => $this->serializeWithSession($cycle))->values()->all(),
                'meta' => ['count' => $cycles->count()],
            ]);
        }

        // A36: a cycle inherits its major program from its academic session; ?majorProgramId= narrows, a scoped caller is confined.
        $this->applyMajorProgramScope($query, $user, 'session', $request);

        return response()->json(['data' => $query->orderByDesc('id')->get()->map(fn(AdmissionCycle $c) => $this->serialize($c))->values()->all()]);
    }

    public function show(Request $request, AdmissionCycle $cycle): JsonResponse
    {
        $user = $this->requireAdminOrStaff($request);
        $this->assertMajorProgramInScope($user, $cycle->session?->major_program_id);

        return response()->json(['data' => $this->serialize($cycle)]);
    }

    public function store(CreateAdmissionCycleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $cycle = $this->cycles->create($request->validated(), $admin);

        return response()->json(['data' => $this->serialize($cycle)], Response::HTTP_CREATED);
    }

    public function update(UpdateAdmissionCycleRequest $request, AdmissionCycle $cycle): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->cycles->update($cycle, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function updateStatus(UpdateAdmissionCycleStatusRequest $request, AdmissionCycle $cycle): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->cycles->updateStatus($cycle, $request->validated('status'), $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function destroy(Request $request, AdmissionCycle $cycle): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->cycles->delete($cycle, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /** GET /admissions/cycles/{cycleId}/requirements */
    public function requirementsIndex(Request $request, int $cycleId): JsonResponse
    {
        $this->requireAdminOrStaff($request);

        $requirements = AdmissionCycleRequirement::query()->where('admission_cycle_id', $cycleId)->get();

        return response()->json(['data' => $requirements->map(fn(AdmissionCycleRequirement $r) => $this->serializeRequirement($r))->values()->all()]);
    }

    public function requirementsStore(CreateAdmissionCycleRequirementRequest $request, AdmissionCycle $cycle): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $requirement = $this->cycles->createRequirement($cycle, $request->validated(), $admin);

        return response()->json(['data' => $this->serializeRequirement($requirement)], Response::HTTP_CREATED);
    }

    public function requirementsDestroy(Request $request, AdmissionCycleRequirement $requirement): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->cycles->deleteRequirement($requirement, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(AdmissionCycle $c): array
    {
        return [
            'id' => $c->id,
            'sessionId' => $c->session_id,
            'status' => $c->status,
            'applicationStartDate' => optional($c->application_start_date)?->toISOString(),
            'applicationEndDate' => optional($c->application_end_date)?->toISOString(),
            'lateApplicationAllowed' => $c->late_application_allowed,
            'lateApplicationFee' => $c->late_application_fee !== null ? (float) $c->late_application_fee : null,
            'maxApplications' => $c->max_applications,
            'requireDocuments' => $c->require_documents,
            'requiredDocuments' => $c->required_documents,
            'notificationEmail' => $c->notification_email,
            'instructions' => $c->instructions,
            'createdAt' => optional($c->created_at)?->toISOString(),
            'updatedAt' => optional($c->updated_at)?->toISOString(),
        ];
    }

    private function serializeWithSession(AdmissionCycle $cycle): array
    {
        $session = $cycle->session;

        return [
            'id' => $cycle->id,
            'status' => $cycle->status,
            'academic_session_id' => $cycle->session_id,
            'session' => $session === null ? null : [
                'id' => $session->id,
                'name' => $session->name,
                'start_date' => optional($session->start_date)?->toDateString(),
                'end_date' => optional($session->end_date)?->toDateString(),
                'is_active' => (bool) $session->is_active,
                'major_program_id' => $session->major_program_id,
            ],
            'application_start_date' => optional($cycle->application_start_date)?->toISOString(),
            'application_end_date' => optional($cycle->application_end_date)?->toISOString(),
            'late_application_allowed' => (bool) $cycle->late_application_allowed,
            'late_application_fee' => $cycle->late_application_fee !== null ? (float) $cycle->late_application_fee : 0,
            'max_applications' => $cycle->max_applications,
            'require_documents' => (bool) $cycle->require_documents,
            'required_documents' => $cycle->required_documents ?? [],
            'notification_email' => $cycle->notification_email,
            'instructions' => $cycle->instructions,
            'created_at' => optional($cycle->created_at)?->toISOString(),
            'updated_at' => optional($cycle->updated_at)?->toISOString(),
        ];
    }

    private function serializeRequirement(AdmissionCycleRequirement $r): array
    {
        return [
            'id' => $r->id,
            'admissionCycleId' => $r->admission_cycle_id,
            'programId' => $r->program_id,
            'minAge' => $r->min_age,
            'maxAge' => $r->max_age,
            'minCredits' => $r->min_credits,
            'requiredSubjects' => $r->required_subjects,
            'description' => $r->description,
            'createdAt' => optional($r->created_at)?->toISOString(),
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

    private function requireAdminOrStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to view this data.');

        return $user;
    }
}
