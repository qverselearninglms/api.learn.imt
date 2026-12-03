<?php

namespace App\Modules\Hostel\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Hostel\HostelBlock;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Hostel\Requests\CreateBlockRequest;
use App\Modules\Hostel\Requests\UpdateBlockRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HostelBlockController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request, int $hostelId): JsonResponse
    {
        $this->authenticatedUser($request);
        $blocks = HostelBlock::query()->where('hostel_id', $hostelId)->orderBy('name')->get();

        return response()->json(['data' => $blocks->map(fn(HostelBlock $b) => $this->serialize($b))->values()->all()]);
    }

    public function show(Request $request, HostelBlock $block): JsonResponse
    {
        $this->authenticatedUser($request);
        $block->load('rooms');

        return response()->json(['data' => $this->serialize($block, includeRooms: true)]);
    }

    public function store(CreateBlockRequest $request, int $hostelId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        abort_if(
            HostelBlock::query()->where('hostel_id', $hostelId)->where('name', $payload['name'])->exists(),
            Response::HTTP_CONFLICT,
            'A block with this name already exists in this hostel.'
        );

        $block = HostelBlock::query()->create(['hostel_id' => $hostelId, 'name' => $payload['name'], 'floors' => $payload['floors']]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'HostelBlock', 'entityId' => $block->id, 'newValues' => $block->only(['hostel_id', 'name', 'floors'])]);

        return response()->json($this->serialize($block), Response::HTTP_CREATED);
    }

    public function update(UpdateBlockRequest $request, HostelBlock $block): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $block->only(['name', 'floors']);

        $block->update(array_filter([
            'name' => $payload['name'] ?? null,
            'floors' => $payload['floors'] ?? null,
        ], static fn($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'HostelBlock', 'entityId' => $block->id, 'oldValues' => $old, 'newValues' => $block->fresh()->only(['name', 'floors'])]);

        return response()->json($this->serialize($block->fresh()));
    }

    public function destroy(Request $request, HostelBlock $block): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $block->only(['name', 'floors', 'is_active']);
        $block->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'HostelBlock', 'entityId' => $block->id, 'oldValues' => $old]);

        return response()->json($this->serialize($block->fresh()));
    }

    private function serialize(HostelBlock $b, bool $includeRooms = false): array
    {
        return [
            'id' => $b->id,
            'hostelId' => $b->hostel_id,
            'name' => $b->name,
            'floors' => $b->floors,
            'isActive' => $b->is_active,
            'rooms' => $includeRooms ? $b->rooms->map(fn($r) => ['id' => $r->id, 'roomNumber' => $r->room_number, 'capacity' => $r->capacity, 'roomType' => $r->room_type])->values()->all() : null,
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
