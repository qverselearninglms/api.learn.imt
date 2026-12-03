<?php

namespace App\Modules\Clearance\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Clearance\ClearanceType;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Clearance\Requests\CreateClearanceTypeRequest;
use App\Modules\Clearance\Requests\UpdateClearanceTypeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClearanceTypeController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => ClearanceType::query()->orderBy('name')->get()->map(fn(ClearanceType $t) => $this->serialize($t))->values()->all()]);
    }

    public function store(CreateClearanceTypeRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $type = ClearanceType::query()->create($payload);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'ClearanceType', 'entityId' => $type->id, 'newValues' => $type->only(['name', 'description', 'is_active'])]);

        return response()->json($this->serialize($type), Response::HTTP_CREATED);
    }

    public function update(UpdateClearanceTypeRequest $request, ClearanceType $clearanceType): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $clearanceType->only(['name', 'description']);

        $clearanceType->update($payload);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'ClearanceType', 'entityId' => $clearanceType->id, 'oldValues' => $old, 'newValues' => $clearanceType->fresh()->only(['name', 'description'])]);

        return response()->json($this->serialize($clearanceType->fresh()));
    }

    public function destroy(Request $request, ClearanceType $clearanceType): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $clearanceType->only(['name', 'description', 'is_active']);
        $clearanceType->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'ClearanceType', 'entityId' => $clearanceType->id, 'oldValues' => $old]);

        return response()->json($this->serialize($clearanceType->fresh()));
    }

    private function serialize(ClearanceType $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'description' => $t->description,
            'isActive' => $t->is_active,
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
