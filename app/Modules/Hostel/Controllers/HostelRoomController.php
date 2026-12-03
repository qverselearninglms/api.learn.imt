<?php

namespace App\Modules\Hostel\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Hostel\HostelRoom;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Hostel\Requests\BulkCreateRoomsRequest;
use App\Modules\Hostel\Requests\CreateRoomRequest;
use App\Modules\Hostel\Requests\UpdateRoomRequest;
use App\Modules\Hostel\Services\HostelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HostelRoomController extends Controller
{
    public function __construct(
        private readonly HostelService $hostel,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request, int $blockId): JsonResponse
    {
        $this->authenticatedUser($request);
        $rooms = HostelRoom::query()->where('block_id', $blockId)->orderBy('room_number')->get();

        return response()->json(['data' => $rooms->map(fn(HostelRoom $r) => $this->serialize($r))->values()->all()]);
    }

    public function show(Request $request, HostelRoom $room): JsonResponse
    {
        $this->authenticatedUser($request);
        $room->load(['block.hostel', 'allocations' => fn($q) => $q->where('status', 'active')->with('student.user')]);

        return response()->json(['data' => array_merge($this->serialize($room), [
            'occupants' => $room->allocations->map(fn($a) => [
                'studentId' => $a->student_id,
                'matricNumber' => $a->student->matric_number,
                'name' => trim(($a->student->user->first_name ?? '') . ' ' . ($a->student->user->last_name ?? '')),
                'sessionId' => $a->session_id,
            ])->values()->all(),
        ])]);
    }

    public function store(CreateRoomRequest $request, int $blockId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        abort_if(
            HostelRoom::query()->where('block_id', $blockId)->where('room_number', $payload['roomNumber'])->exists(),
            Response::HTTP_CONFLICT,
            'This room number already exists in this block.'
        );

        $room = HostelRoom::query()->create([
            'block_id' => $blockId,
            'room_number' => $payload['roomNumber'],
            'floor' => $payload['floor'],
            'capacity' => $payload['capacity'],
            'room_type' => $payload['roomType'],
            'is_available' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'HostelRoom', 'entityId' => $room->id, 'newValues' => $room->only(['block_id', 'room_number', 'floor', 'capacity', 'room_type', 'is_available'])]);

        return response()->json($this->serialize($room), Response::HTTP_CREATED);
    }

    public function bulkStore(BulkCreateRoomsRequest $request, int $blockId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $result = $this->hostel->bulkCreateRooms($blockId, $request->validated('rooms'), $admin);

        return response()->json($result, Response::HTTP_CREATED);
    }

    public function update(UpdateRoomRequest $request, HostelRoom $room): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $room->only(['room_number', 'floor', 'capacity', 'room_type', 'is_available']);

        $room->update(array_filter([
            'room_number' => $payload['roomNumber'] ?? null,
            'floor' => $payload['floor'] ?? null,
            'capacity' => $payload['capacity'] ?? null,
            'room_type' => $payload['roomType'] ?? null,
            'is_available' => array_key_exists('isAvailable', $payload) ? $payload['isAvailable'] : null,
        ], static fn($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'HostelRoom', 'entityId' => $room->id, 'oldValues' => $old, 'newValues' => $room->fresh()->only(['room_number', 'floor', 'capacity', 'room_type', 'is_available'])]);

        return response()->json($this->serialize($room->fresh()));
    }

    public function available(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $request->validate(['sessionId' => ['required', 'integer']]);

        $filters = $request->only(['hostelId', 'hostelType', 'roomType']);
        $rooms = $this->hostel->availableRooms($filters, $request->integer('sessionId'));

        return response()->json(['data' => $rooms->map(fn(HostelRoom $r) => [
            'id' => $r->id,
            'roomNumber' => $r->room_number,
            'floor' => $r->floor,
            'capacity' => $r->capacity,
            'roomType' => $r->room_type,
            'currentOccupancy' => $r->active_allocations_count,
            'vacancies' => $r->capacity - $r->active_allocations_count,
            'block' => ['name' => $r->block->name, 'hostel' => ['name' => $r->block->hostel->name, 'hostelType' => $r->block->hostel->hostel_type]],
        ])->values()->all()]);
    }

    private function serialize(HostelRoom $r): array
    {
        return [
            'id' => $r->id,
            'blockId' => $r->block_id,
            'roomNumber' => $r->room_number,
            'floor' => $r->floor,
            'capacity' => $r->capacity,
            'roomType' => $r->room_type,
            'isAvailable' => $r->is_available,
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
