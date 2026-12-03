<?php

namespace App\Modules\Hostel\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Hostel\Hostel;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Hostel\Requests\CreateHostelRequest;
use App\Modules\Hostel\Requests\UpdateHostelRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HostelController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => Hostel::query()->orderBy('name')->get()->map(fn(Hostel $h) => $this->serialize($h))->values()->all()]);
    }

    public function show(Request $request, Hostel $hostel): JsonResponse
    {
        $this->authenticatedUser($request);
        $hostel->load('blocks');

        return response()->json(['data' => $this->serialize($hostel, includeBlocks: true)]);
    }

    public function store(CreateHostelRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $hostel = Hostel::query()->create(['name' => $payload['name'], 'hostel_type' => $payload['hostelType'], 'address' => $payload['address'] ?? null]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Hostel', 'entityId' => $hostel->id, 'newValues' => $hostel->only(['name', 'hostel_type', 'address', 'is_active'])]);

        return response()->json($this->serialize($hostel), Response::HTTP_CREATED);
    }

    public function update(UpdateHostelRequest $request, Hostel $hostel): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $hostel->only(['name', 'hostel_type', 'address']);

        $hostel->update(array_filter([
            'name' => $payload['name'] ?? null,
            'hostel_type' => $payload['hostelType'] ?? null,
            'address' => array_key_exists('address', $payload) ? $payload['address'] : null,
        ], static fn($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Hostel', 'entityId' => $hostel->id, 'oldValues' => $old, 'newValues' => $hostel->fresh()->only(['name', 'hostel_type', 'address'])]);

        return response()->json($this->serialize($hostel->fresh()));
    }

    public function destroy(Request $request, Hostel $hostel): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $hostel->only(['name', 'hostel_type', 'address', 'is_active']);
        $hostel->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Hostel', 'entityId' => $hostel->id, 'oldValues' => $old]);

        return response()->json($this->serialize($hostel->fresh()));
    }

    private function serialize(Hostel $h, bool $includeBlocks = false): array
    {
        return [
            'id' => $h->id,
            'name' => $h->name,
            'hostelType' => $h->hostel_type,
            'address' => $h->address,
            'isActive' => $h->is_active,
            'blocks' => $includeBlocks ? $h->blocks->map(fn($b) => ['id' => $b->id, 'name' => $b->name, 'floors' => $b->floors])->values()->all() : null,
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
