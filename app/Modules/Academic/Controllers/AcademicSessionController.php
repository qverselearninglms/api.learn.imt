<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Modules\Academic\Requests\CreateSessionRequest;
use App\Modules\Academic\Requests\UpdateSessionRequest;
use App\Modules\Academic\Services\AcademicService;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

class AcademicSessionController extends Controller
{
    public function __construct(
        private readonly AcademicService $academic,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $sessions = AcademicSession::query()->orderByDesc('start_date')->get();

        return response()->json(['data' => $sessions->map(fn(AcademicSession $s) => $this->serialize($s))->values()->all()]);
    }

    /** The caller's own active session (2026-10-29); ?majorProgramId= picks another major program's. */
    public function active(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $session = app(\App\Modules\Academic\Services\ActiveTermResolver::class)
            ->sessionForUser($user, $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null);
        abort_if($session === null, Response::HTTP_NOT_FOUND, 'No active academic session.');

        return response()->json(['data' => $this->serialize($session)]);
    }

    public function show(Request $request, AcademicSession $session): JsonResponse
    {
        $this->authenticatedUser($request);
        $session->load('semesters');

        return response()->json(['data' => [
            ...$this->serialize($session),
            'semesters' => $session->semesters->map(fn($s) => ['id' => $s->id, 'name' => $s->name, 'isActive' => $s->is_active])->values()->all(),
        ]]);
    }

    public function store(CreateSessionRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $this->academic->assertNoOverlap($payload['majorProgramId'] ?? null, $payload['startDate'], $payload['endDate']);

        $session = AcademicSession::query()->create([
            'name' => $payload['name'],
            'start_date' => $payload['startDate'],
            'end_date' => $payload['endDate'],
            'is_active' => false,
            'major_program_id' => $payload['majorProgramId'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AcademicSession', 'entityId' => $session->id, 'newValues' => $payload]);
        Log::info('Academic session created', ['sessionId' => $session->id, 'adminId' => $admin->id]);

        // isActive is created false and then routed through activateSession()
        // rather than written directly — that's the only path that deactivates
        // every other session in a transaction, preserving the "only one
        // isActive session at a time" invariant.
        if ($payload['isActive'] ?? false) {
            $session = $this->academic->activateSession($session, $admin);
        }

        return response()->json(['data' => $this->serialize($session)], Response::HTTP_CREATED);
    }

    public function update(UpdateSessionRequest $request, AcademicSession $session): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $session->only(['name', 'start_date', 'end_date', 'major_program_id']);
        $currentMajorProgramId = $session->major_program_id !== null ? (int) $session->major_program_id : null;
        $requestedMajorProgramId = isset($payload['majorProgramId']) ? (int) $payload['majorProgramId'] : null;
        $movesScope = array_key_exists('majorProgramId', $payload) && $requestedMajorProgramId !== $currentMajorProgramId;
        $targetMajorProgramId = $movesScope ? $requestedMajorProgramId : $currentMajorProgramId;

        $start = $payload['startDate'] ?? $session->start_date?->toDateString();
        $end = $payload['endDate'] ?? $session->end_date?->toDateString();
        abort_if($start !== null && $end !== null && $end <= $start, Response::HTTP_UNPROCESSABLE_ENTITY, 'The end date must be after the start date.');
        if ($start !== null && $end !== null) {
            $this->academic->assertNoOverlap($targetMajorProgramId, $start, $end, $session->id);
        }
        // The name must be free there (the request's own rule only runs when
        // a name is sent; a move alone would hit the unique index).
        $name = $payload['name'] ?? $session->name;
        abort_if($movesScope && AcademicSession::query()->where('id', '!=', $session->id)->where('name', $name)->where('major_program_id', $targetMajorProgramId)->exists(),
            Response::HTTP_UNPROCESSABLE_ENTITY, "SESSION_NAME_TAKEN: a session named {$name} already exists there. Rename one of them first.");
        // One active session per scope: an active session can't join a
        // major program that already runs one.
        if ($movesScope && $session->is_active) {
            $running = $this->academic->sameScope(AcademicSession::query()->where('id', '!=', $session->id), $targetMajorProgramId)
                ->where('is_active', true)->first();
            abort_if($running !== null, Response::HTTP_CONFLICT, "SESSION_STILL_RUNNING: {$running?->name} is already the active session there. Deactivate one of them first.");
        }

        $session->update(array_filter([
            'name' => $payload['name'] ?? null,
            'start_date' => $payload['startDate'] ?? null,
            'end_date' => $payload['endDate'] ?? null,
        ], static fn ($v) => $v !== null) + ($movesScope ? ['major_program_id' => $targetMajorProgramId] : []));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AcademicSession', 'entityId' => $session->id, 'oldValues' => $old, 'newValues' => $payload]);

        // isActive goes through activation (one active session and semester per scope).
        if (array_key_exists('isActive', $payload) && (bool) $payload['isActive'] !== (bool) $session->fresh()->is_active) {
            $payload['isActive'] ? $this->academic->activateSession($session->fresh(), $admin) : $this->academic->deactivateSession($session->fresh(), $admin);
        }

        return response()->json(['data' => $this->serialize($session->fresh())]);
    }

    public function activate(Request $request, AcademicSession $session): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->academic->activateSession($session, $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function deletePreview(Request $request, int $id): JsonResponse
    {
        $this->requireAdmin($request);
        $session = AcademicSession::query()->find($id);
        if ($session === null) {
            return response()->json([
                'message' => 'Academic session not found.',
                'error' => 'SESSION_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json(['data' => $this->academic->previewSessionDeletion($session)]);
    }

    public function deleteWithSemesters(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $session = AcademicSession::query()->find($id);
        if ($session === null) {
            return response()->json([
                'message' => 'Academic session not found.',
                'error' => 'SESSION_NOT_FOUND',
            ], Response::HTTP_NOT_FOUND);
        }

        $payload = $request->all();
        if (($payload['mode'] ?? null) === 'reassign_semesters' && ! isset($payload['target_session_id'])) {
            return response()->json([
                'message' => 'A target session is required when reassigning semesters.',
                'error' => 'TARGET_SESSION_REQUIRED',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validator = Validator::make($payload, [
            'mode' => ['required', 'in:delete_semesters,reassign_semesters'],
            'target_session_id' => ['nullable', 'integer'],
            'force' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            throw new HttpResponseException(response()->json([
                'message' => 'The selected session deletion request is invalid.',
                'error' => 'INVALID_DELETE_REQUEST',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        if ($payload['mode'] === 'delete_semesters' && isset($payload['target_session_id'])) {
            return response()->json([
                'message' => 'A target session is not allowed when deleting semesters.',
                'error' => 'INVALID_DELETE_REQUEST',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->academic->deleteSessionWithSemesters(
            $session,
            $admin,
            $payload['mode'],
            isset($payload['target_session_id']) ? (int) $payload['target_session_id'] : null,
            (bool) ($payload['force'] ?? false)
        );

        return response()->json(['data' => $result]);
    }

    public function destroy(Request $request, AcademicSession $session): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->academic->deleteSession($session, $admin);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    private function serialize(AcademicSession $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'startDate' => optional($s->start_date)?->toDateString(),
            'endDate' => optional($s->end_date)?->toDateString(),
            'isActive' => $s->is_active,
            'majorProgramId' => $s->major_program_id,
            // B24.4 — a lock had no visible signal anywhere; the sandbox contract
            // already defines these two fields on the session/semester resource.
            'lockedAt' => optional($s->locked_at)?->toISOString(),
            'lockedBy' => $s->locked_by,
            'createdAt' => optional($s->created_at)?->toISOString(),
            'updatedAt' => optional($s->updated_at)?->toISOString(),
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
