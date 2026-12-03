<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\User;
use App\Modules\Admission\Requests\EntryVerificationDecisionRequest;
use App\Modules\Admission\Services\EntryVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Direct-entry and transfer verification queue (2026-11-28), admin and
 * super admin, scoped to the admin's major programmes.
 */
class EntryVerificationController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly EntryVerificationService $service) {}

    /** GET /admissions/entry-verifications?status=PENDING|APPROVED|REJECTED&search=&majorProgramId= */
    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $status = strtoupper((string) $request->query('status', 'PENDING'));
        abort_unless(in_array($status, EntryVerificationService::STATUSES, true), Response::HTTP_UNPROCESSABLE_ENTITY, 'Unknown status.');

        return response()->json(['data' => $this->service->list($status, $request->query('search'), $this->resolveMajorProgramScopeIds($admin, $request))]);
    }

    /** POST /admissions/entry-verifications/{choiceId}/approve { levelId?, note? } */
    public function approve(EntryVerificationDecisionRequest $request, int $choiceId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $d = $request->validated();

        return response()->json(['data' => $this->service->approve($this->choice($admin, $choiceId), isset($d['levelId']) ? (int) $d['levelId'] : null, $d['note'] ?? null, $admin)]);
    }

    /** POST /admissions/entry-verifications/{choiceId}/change-to-utme { note? } */
    public function changeToUtme(EntryVerificationDecisionRequest $request, int $choiceId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->service->changeToUtme($this->choice($admin, $choiceId), $request->validated()['note'] ?? null, $admin)]);
    }

    /** POST /admissions/entry-verifications/{choiceId}/reject { note } */
    public function reject(EntryVerificationDecisionRequest $request, int $choiceId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $note = trim((string) ($request->validated()['note'] ?? ''));
        abort_if($note === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'Say why the qualification was not accepted.');

        return response()->json(['data' => $this->service->reject($this->choice($admin, $choiceId), $note, $admin)]);
    }

    private function choice(User $admin, int $id): AdmissionProgramChoice
    {
        $choice = AdmissionProgramChoice::query()->with('program')->findOrFail($id);
        $this->assertMajorProgramInScope($admin, $choice->program?->major_program_id !== null ? (int) $choice->program->major_program_id : null);

        return $choice;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
