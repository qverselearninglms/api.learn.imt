<?php

namespace App\Modules\Demographics\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Demographics\LocalGovernment;
use App\Models\User;
use App\Modules\Demographics\Requests\CreateLocalGovernmentRequest;
use App\Modules\Demographics\Requests\UpdateLocalGovernmentRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LocalGovernmentController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = LocalGovernment::query();
        if ($request->filled('stateId')) {
            $query->where('state_id', $request->integer('stateId'));
        }
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->string('search') . '%');
        }
        if ($request->has('isActive')) {
            $query->where('is_active', $request->boolean('isActive'));
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(LocalGovernment $l) => $this->serialize($l))->values()->all()]);
    }

    public function show(Request $request, LocalGovernment $localGovernment): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($localGovernment)]);
    }

    public function store(CreateLocalGovernmentRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $localGovernment = LocalGovernment::query()->create([
            'state_id' => $payload['stateId'],
            'name' => $payload['name'],
            'is_active' => $payload['isActive'] ?? true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'LocalGovernment', 'entityId' => $localGovernment->id, 'newValues' => $payload]);
        Log::info('LocalGovernment created', ['localGovernmentId' => $localGovernment->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($localGovernment)], Response::HTTP_CREATED);
    }

    public function update(UpdateLocalGovernmentRequest $request, LocalGovernment $localGovernment): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $localGovernment->only(['name', 'is_active']);

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $localGovernment->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'LocalGovernment', 'entityId' => $localGovernment->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($localGovernment->fresh())]);
    }

    /**
     * demographics_workflow.md §3 — "Delete permanently — no children to
     * guard against." Unlike Country/State, nothing references an LGA.
     */
    public function destroy(Request $request, LocalGovernment $localGovernment): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $old = $this->serialize($localGovernment);
        $localGovernment->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'LocalGovernment', 'entityId' => $localGovernment->id, 'oldValues' => $old]);
        Log::info('LocalGovernment deleted', ['localGovernmentId' => $localGovernment->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(LocalGovernment $l): array
    {
        return [
            'id' => $l->id,
            'stateId' => $l->state_id,
            'name' => $l->name,
            'isActive' => $l->is_active,
            'createdAt' => optional($l->created_at)?->toISOString(),
            'updatedAt' => optional($l->updated_at)?->toISOString(),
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
