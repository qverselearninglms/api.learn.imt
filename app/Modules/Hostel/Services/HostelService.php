<?php

namespace App\Modules\Hostel\Services;

use App\Models\Hostel\HostelAllocation;
use App\Models\Hostel\HostelRoom;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * hostel_workflow.md. Gender-matched, capacity-checked room allocation.
 */
class HostelService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly NotificationService $notification,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $rooms
     * @return array{created: int, errors: array<int, array{roomNumber: string, message: string}>}
     */
    public function bulkCreateRooms(int $blockId, array $rooms, User $admin): array
    {
        $created = 0;
        $errors = [];

        foreach ($rooms as $room) {
            if (HostelRoom::query()->where('block_id', $blockId)->where('room_number', $room['roomNumber'])->exists()) {
                $errors[] = ['roomNumber' => $room['roomNumber'], 'message' => 'Room number already exists in this block.'];

                continue;
            }

            HostelRoom::query()->create([
                'block_id' => $blockId,
                'room_number' => $room['roomNumber'],
                'floor' => $room['floor'],
                'capacity' => $room['capacity'],
                'room_type' => $room['roomType'],
                'is_available' => true,
            ]);
            $created++;
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'HostelRoom', 'entityId' => $blockId, 'newValues' => ['bulkCreated' => $created, 'errors' => count($errors)]]);
        Log::info('Bulk hostel rooms created', ['blockId' => $blockId, 'created' => $created, 'errors' => count($errors)]);

        return ['created' => $created, 'errors' => $errors];
    }

    /**
     * hostel_workflow.md §2 — gender match, capacity, and duplicate-per-session
     * checks. The optional hostel-fee-paid check is skipped: no reliable
     * "Hostel Fee" FeeType convention exists yet (documented deviation, not
     * a silent gap — the workflow doc marks it optional).
     */
    public function allocate(int $studentId, int $roomId, int $sessionId, User $admin): HostelAllocation
    {
        /** @var Student $student */
        $student = Student::query()->findOrFail($studentId);
        abort_unless($student->status === 'ACTIVE', Response::HTTP_BAD_REQUEST, 'Student is not ACTIVE.');

        /** @var HostelRoom $room */
        $room = HostelRoom::query()->with('block.hostel')->findOrFail($roomId);

        $hostelType = strtoupper($room->block->hostel->hostel_type);
        $expectedGender = $hostelType === 'MALE' ? 'MALE' : ($hostelType === 'FEMALE' ? 'FEMALE' : null);
        abort_if($expectedGender !== null && $student->gender !== $expectedGender, Response::HTTP_BAD_REQUEST, 'Gender mismatch between student and hostel type.');

        $allocation = DB::transaction(function () use ($studentId, $roomId, $sessionId) {
            /** @var HostelRoom $lockedRoom */
            $lockedRoom = HostelRoom::query()->whereKey($roomId)->lockForUpdate()->firstOrFail();

            $activeCount = HostelAllocation::query()->where('room_id', $roomId)->where('session_id', $sessionId)->where('status', 'active')->lockForUpdate()->count();
            abort_if($activeCount >= $lockedRoom->capacity, Response::HTTP_BAD_REQUEST, 'This room is at full capacity for the selected session.');

            $alreadyAllocated = HostelAllocation::query()->where('student_id', $studentId)->where('session_id', $sessionId)->where('status', 'active')->exists();
            abort_if($alreadyAllocated, Response::HTTP_CONFLICT, 'Student is already allocated a room for this session.');

            return HostelAllocation::query()->create([
                'student_id' => $studentId,
                'room_id' => $roomId,
                'session_id' => $sessionId,
                'status' => 'active',
                'allocated_at' => now(),
            ]);
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'HostelAllocation', 'entityId' => $allocation->id, 'newValues' => $allocation->only(['student_id', 'room_id', 'session_id', 'status', 'allocated_at'])]);
        Log::info('Student allocated to hostel room', ['studentId' => $studentId, 'roomId' => $roomId, 'allocationId' => $allocation->id]);

        $allocation->load('room.block.hostel');

        try {
            $this->notification->send([
                'userId' => $student->user_id,
                'channel' => 'IN_APP',
                'subject' => 'Hostel room allocated',
                'body' => "You have been allocated to room {$allocation->room->room_number} in {$allocation->room->block->hostel->name} for the current session.",
            ], $admin);
        } catch (Throwable $e) {
            Log::warning('Notification failed for hostel allocation', ['allocationId' => $allocation->id, 'error' => $e->getMessage()]);
        }

        return $allocation;
    }

    public function vacate(HostelAllocation $allocation, User $admin): HostelAllocation
    {
        abort_unless($allocation->status === 'active', Response::HTTP_BAD_REQUEST, 'This allocation is not active.');

        $old = $allocation->only(['status', 'vacated_at']);
        $allocation->update(['status' => 'vacated', 'vacated_at' => now()]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'HostelAllocation', 'entityId' => $allocation->id, 'oldValues' => $old, 'newValues' => $allocation->fresh()->only(['status', 'vacated_at'])]);
        Log::info('Student vacated hostel room', ['allocationId' => $allocation->id]);

        return $allocation->fresh();
    }

    /**
     * hostel_workflow.md §3 — only rooms with vacancies AND isAvailable=true.
     */
    public function availableRooms(array $filters, int $sessionId): Collection
    {
        $query = HostelRoom::query()
            ->with('block.hostel')
            ->where('is_available', true)
            ->withCount(['allocations as active_allocations_count' => fn($q) => $q->where('session_id', $sessionId)->where('status', 'active')]);

        if (! empty($filters['hostelId'])) {
            $query->whereHas('block', fn($q) => $q->where('hostel_id', $filters['hostelId']));
        }
        if (! empty($filters['hostelType'])) {
            $query->whereHas('block.hostel', fn($q) => $q->where('hostel_type', $filters['hostelType']));
        }
        if (! empty($filters['roomType'])) {
            $query->where('room_type', $filters['roomType']);
        }

        return $query->get()->filter(fn(HostelRoom $r) => $r->capacity - $r->active_allocations_count > 0)->values();
    }
}
