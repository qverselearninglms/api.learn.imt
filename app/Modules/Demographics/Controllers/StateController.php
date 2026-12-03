<?php

namespace App\Modules\Demographics\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Demographics\State;
use App\Models\User;
use App\Modules\Demographics\Requests\CreateStateRequest;
use App\Modules\Demographics\Requests\UpdateStateRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class StateController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = State::query();
        if ($request->filled('countryId')) {
            $query->where('country_id', $request->integer('countryId'));
        }
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->string('search') . '%');
        }
        if ($request->has('isActive')) {
            $query->where('is_active', $request->boolean('isActive'));
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(State $s) => $this->serialize($s))->values()->all()]);
    }

    public function show(Request $request, State $state): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($state)]);
    }

    public function store(CreateStateRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $state = State::query()->create([
            'country_id' => $payload['countryId'],
            'name' => $payload['name'],
            'code' => $payload['code'] ?? null,
            'is_active' => $payload['isActive'] ?? true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'State', 'entityId' => $state->id, 'newValues' => $payload]);
        Log::info('State created', ['stateId' => $state->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($state)], Response::HTTP_CREATED);
    }

    public function update(UpdateStateRequest $request, State $state): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $state->only(['name', 'code', 'is_active']);

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('code', $payload)) {
            $updates['code'] = $payload['code'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $state->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'State', 'entityId' => $state->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($state->fresh())]);
    }

    /**
     * demographics_workflow.md §3 — 400 if the state has any
     * LocalGovernment rows, a hard delete otherwise.
     */
    public function destroy(Request $request, State $state): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $lgaCount = $state->localGovernments()->count();
        abort_if($lgaCount > 0, Response::HTTP_BAD_REQUEST, "Cannot delete — {$lgaCount} local government(s) still reference this state.");

        $old = $this->serialize($state);
        $state->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'State', 'entityId' => $state->id, 'oldValues' => $old]);
        Log::info('State deleted', ['stateId' => $state->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(State $s): array
    {
        return [
            'id' => $s->id,
            'countryId' => $s->country_id,
            'name' => $s->name,
            'code' => $s->code,
            'isActive' => $s->is_active,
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
