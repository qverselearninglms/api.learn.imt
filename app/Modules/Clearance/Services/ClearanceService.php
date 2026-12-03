<?php

namespace App\Modules\Clearance\Services;

use App\Models\Clearance\ClearanceType;
use App\Models\Clearance\StudentClearance;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * clearance_workflow.md. Multi-checkpoint approval process — one
 * StudentClearance row per (student, clearanceType), re-requestable after
 * rejection rather than recreated (unique constraint).
 */
class ClearanceService
{
    public function __construct(private readonly AuditService $audit, private readonly NotificationService $notification)
    {
    }

    /**
     * clearance_workflow.md §2 — APPROVED/PENDING existing records conflict;
     * a REJECTED one resets to PENDING instead of a new row (unique
     * [studentId, clearanceTypeId]).
     */
    public function requestClearance(int $studentId, int $clearanceTypeId, User $actor): StudentClearance
    {
        /** @var Student $student */
        $student = Student::query()->findOrFail($studentId);
        abort_unless($student->status === 'ACTIVE', Response::HTTP_BAD_REQUEST, 'Student is not ACTIVE.');

        ClearanceType::query()->findOrFail($clearanceTypeId);

        $existing = StudentClearance::query()->where('student_id', $studentId)->where('clearance_type_id', $clearanceTypeId)->first();

        if ($existing !== null) {
            abort_if($existing->status === 'APPROVED', Response::HTTP_BAD_REQUEST, 'Student is already cleared for this type.');
            abort_if($existing->status === 'PENDING', Response::HTTP_BAD_REQUEST, 'Clearance already requested for this type.');

            $existing->update(['status' => 'PENDING', 'approver_id' => null, 'approved_at' => null, 'comments' => null, 'requested_at' => now()]);
            $clearance = $existing->fresh();
        } else {
            $clearance = StudentClearance::query()->create([
                'student_id' => $studentId,
                'clearance_type_id' => $clearanceTypeId,
                'status' => 'PENDING',
                'requested_at' => now(),
            ]);
        }

        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'StudentClearance', 'entityId' => $clearance->id, 'newValues' => $clearance->only(['student_id', 'clearance_type_id', 'status'])]);
        Log::info('Clearance requested', ['studentId' => $studentId, 'clearanceTypeId' => $clearanceTypeId, 'clearanceId' => $clearance->id]);

        return $clearance->load('clearanceType');
    }

    /**
     * @return array<int, StudentClearance>
     */
    public function requestAll(int $studentId, User $actor): array
    {
        /** @var Student $student */
        $student = Student::query()->findOrFail($studentId);
        abort_unless($student->status === 'ACTIVE', Response::HTTP_BAD_REQUEST, 'Student is not ACTIVE.');

        return DB::transaction(function () use ($studentId, $actor) {
            $types = ClearanceType::query()->where('is_active', true)->get();
            $results = [];

            foreach ($types as $type) {
                $existing = StudentClearance::query()->where('student_id', $studentId)->where('clearance_type_id', $type->id)->first();

                if ($existing === null) {
                    $results[] = StudentClearance::query()->create([
                        'student_id' => $studentId,
                        'clearance_type_id' => $type->id,
                        'status' => 'PENDING',
                        'requested_at' => now(),
                    ]);
                } elseif ($existing->status === 'REJECTED') {
                    $existing->update(['status' => 'PENDING', 'approver_id' => null, 'approved_at' => null, 'comments' => null, 'requested_at' => now()]);
                    $results[] = $existing->fresh();
                }
                // PENDING/APPROVED existing records are skipped per workflow §2.
            }

            $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'StudentClearance', 'entityId' => $studentId, 'newValues' => ['requestAll' => true, 'count' => count($results)]]);
            Log::info('Bulk clearance requested', ['studentId' => $studentId, 'count' => count($results)]);

            return $results;
        });
    }

    /**
     * clearance_workflow.md §3 — Bursary/Library types get an automatic
     * pre-check before an approver's decision is even honored.
     */
    public function approve(StudentClearance $clearance, ?string $comments, User $approver): StudentClearance
    {
        abort_unless($clearance->status === 'PENDING', Response::HTTP_BAD_REQUEST, 'Only PENDING clearances can be approved.');

        $typeName = $clearance->clearanceType()->value('name');

        if ($typeName === 'Bursary') {
            $hasOutstanding = Invoice::query()->where('student_id', $clearance->student_id)->where('status', 'PENDING')->exists();
            abort_if($hasOutstanding, Response::HTTP_BAD_REQUEST, 'Student has outstanding invoices — bursary clearance cannot be approved.');
        }

        $old = $clearance->only(['status', 'approver_id', 'approved_at', 'comments']);
        $clearance->update(['status' => 'APPROVED', 'approver_id' => $approver->id, 'approved_at' => now(), 'comments' => $comments]);

        $this->audit->log(['userId' => $approver->id, 'action' => 'APPROVE', 'entityType' => 'StudentClearance', 'entityId' => $clearance->id, 'oldValues' => $old, 'newValues' => $clearance->fresh()->only(['status', 'approver_id', 'approved_at', 'comments'])]);
        Log::info('Clearance approved', ['clearanceId' => $clearance->id, 'approverId' => $approver->id, 'type' => $typeName]);

        try {
            $studentUserId = Student::query()->where('id', $clearance->student_id)->value('user_id');

            if ($studentUserId !== null) {
                $this->notification->send([
                    'userId' => $studentUserId,
                    'channel' => 'IN_APP',
                    'subject' => 'Clearance approved',
                    'body' => "Your {$typeName} clearance has been approved.",
                ], $approver);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify student of clearance approval', ['clearanceId' => $clearance->id, 'error' => $e->getMessage()]);
        }

        $summary = $this->getSummary($clearance->student_id);
        if ($summary['isFullyCleared']) {
            Log::info('Student fully cleared', ['studentId' => $clearance->student_id]);
        }

        return $clearance->fresh();
    }

    public function reject(StudentClearance $clearance, string $comments, User $approver): StudentClearance
    {
        abort_unless($clearance->status === 'PENDING', Response::HTTP_BAD_REQUEST, 'Only PENDING clearances can be rejected.');

        $typeName = $clearance->clearanceType()->value('name');

        $old = $clearance->only(['status', 'approver_id', 'approved_at', 'comments']);
        $clearance->update(['status' => 'REJECTED', 'approver_id' => $approver->id, 'approved_at' => now(), 'comments' => $comments]);

        $this->audit->log(['userId' => $approver->id, 'action' => 'REJECT', 'entityType' => 'StudentClearance', 'entityId' => $clearance->id, 'oldValues' => $old, 'newValues' => $clearance->fresh()->only(['status', 'approver_id', 'approved_at', 'comments'])]);
        Log::info('Clearance rejected', ['clearanceId' => $clearance->id, 'approverId' => $approver->id]);

        try {
            $studentUserId = Student::query()->where('id', $clearance->student_id)->value('user_id');

            if ($studentUserId !== null) {
                $this->notification->send([
                    'userId' => $studentUserId,
                    'channel' => 'IN_APP',
                    'subject' => 'Clearance rejected',
                    'body' => "Your {$typeName} clearance was rejected. Reason: {$comments}",
                ], $approver);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify student of clearance rejection', ['clearanceId' => $clearance->id, 'error' => $e->getMessage()]);
        }

        return $clearance->fresh();
    }

    /**
     * clearance_README.md "GET /clearance/student/:studentId/status".
     */
    public function getSummary(int $studentId): array
    {
        $types = ClearanceType::query()->where('is_active', true)->get();
        $clearances = StudentClearance::query()->where('student_id', $studentId)->get()->keyBy('clearance_type_id');

        $rows = $types->map(function (ClearanceType $type) use ($clearances) {
            $clearance = $clearances->get($type->id);

            return [
                'clearanceType' => ['id' => $type->id, 'name' => $type->name],
                'status' => $clearance?->status ?? 'NOT_REQUESTED',
                'approverId' => $clearance?->approver_id,
                'approvedAt' => optional($clearance?->approved_at)?->toISOString(),
                'comments' => $clearance?->comments,
            ];
        });

        $totalCleared = $rows->where('status', 'APPROVED')->count();

        return [
            'studentId' => $studentId,
            'totalRequired' => $types->count(),
            'totalCleared' => $totalCleared,
            'isFullyCleared' => $types->count() > 0 && $totalCleared === $types->count(),
            'clearances' => $rows->values()->all(),
        ];
    }
}
