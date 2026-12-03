<?php

namespace App\Modules\Hostel\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Hostel\HostelAllocation;
use App\Models\User;
use App\Modules\Hostel\Requests\CreateAllocationRequest;
use App\Modules\Hostel\Services\HostelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HostelAllocationController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly HostelService $hostel)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireStaff($request);

        $query = HostelAllocation::query()->with('room.block.hostel');
        foreach (['sessionId' => 'session_id', 'studentId' => 'student_id'] as $input => $column) {
            if ($request->filled($input)) {
                $query->where($column, $request->query($input));
            }
        }
        if ($request->filled('hostelId')) {
            $query->whereHas('room.block', fn($q) => $q->where('hostel_id', $request->integer('hostelId')));
        }

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // A36/"Hostels (Allocations)" — previously send-only, no
        // server-side enforcement). Hostels/blocks/rooms themselves stay
        // unscoped (no program relationship, confirmed in the inventory
        // doc) — only the allocation record, scoped through its student.
        $this->applyMajorProgramScope($query, $user, 'student.program', $request);

        $paginator = $query->orderByDesc('id')->paginate(min(max((int) $request->integer('limit', 15), 1), 100));

        return response()->json([
            'data' => collect($paginator->items())->map(fn(HostelAllocation $a) => $this->serialize($a))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        $allocations = HostelAllocation::query()->with('room.block.hostel')->where('student_id', $studentId)->orderByDesc('id')->get();

        return response()->json(['data' => $allocations->map(fn(HostelAllocation $a) => $this->serialize($a))->values()->all()]);
    }

    public function store(CreateAllocationRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $allocation = $this->hostel->allocate($payload['studentId'], $payload['roomId'], $payload['sessionId'], $admin);

        return response()->json([
            'id' => $allocation->id,
            'studentId' => $allocation->student_id,
            'roomId' => $allocation->room_id,
            'sessionId' => $allocation->session_id,
            'status' => $allocation->status,
            'allocatedAt' => optional($allocation->allocated_at)?->toISOString(),
            'room' => ['roomNumber' => $allocation->room->room_number, 'block' => ['name' => $allocation->room->block->name, 'hostel' => ['name' => $allocation->room->block->hostel->name]]],
        ], Response::HTTP_CREATED);
    }

    public function vacate(Request $request, HostelAllocation $allocation): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->hostel->vacate($allocation, $admin);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'vacatedAt' => optional($updated->vacated_at)?->toISOString(),
        ]);
    }

    private function serialize(HostelAllocation $a): array
    {
        return [
            'id' => $a->id,
            'studentId' => $a->student_id,
            'roomId' => $a->room_id,
            'sessionId' => $a->session_id,
            'status' => $a->status,
            'allocatedAt' => optional($a->allocated_at)?->toISOString(),
            'vacatedAt' => optional($a->vacated_at)?->toISOString(),
            'room' => $a->relationLoaded('room') && $a->room !== null ? ['roomNumber' => $a->room->room_number, 'block' => ['name' => $a->room->block->name, 'hostel' => ['name' => $a->room->block->hostel->name]]] : null,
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

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
