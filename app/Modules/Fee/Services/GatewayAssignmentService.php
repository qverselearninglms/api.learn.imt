<?php

namespace App\Modules\Fee\Services;

use App\Models\Academic\MajorProgram;
use App\Models\Payment\GatewayAssignmentHistory;
use App\Models\Payment\Invoice;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\PaymentGateway;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Exceptions\PaymentRoutingException;

/**
 * Payment routing (proposal, 2026-09-29) §2-3. Resolves which gateway a
 * payment should use (the core of the whole feature), and owns the
 * admin-facing routing CRUD + history.
 */
class GatewayAssignmentService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * API_CONTRACTS.md §7 — invoice's major program -> that program's
     * effectiveGatewayId -> the default. Same major-program resolution
     * InvoiceController::serialize() already uses (student's program
     * first, the fee type's own scope as fallback). Returns null when
     * nothing resolves to a ready gateway — the caller 502s
     * GATEWAY_NOT_CONFIGURED.
     */
    public function resolveForInvoice(Invoice $invoice): ?PaymentGateway
    {
        $invoice->loadMissing(['student.program', 'feeType']);
        $majorProgramId = $invoice->student?->program?->major_program_id ?? $invoice->feeType?->major_program_id;

        return $this->effectiveGateway($majorProgramId);
    }

    public function effectiveGateway(?int $majorProgramId): ?PaymentGateway
    {
        $gatewayId = null;

        if ($majorProgramId !== null) {
            $assignment = MajorProgramGatewayAssignment::query()->where('major_program_id', $majorProgramId)->first();
            $gatewayId = $this->effectiveGatewayIdFromAssignment($assignment);
        }

        if ($gatewayId === null) {
            $default = MajorProgramGatewayAssignment::query()->whereNull('major_program_id')->first();
            $gatewayId = $this->effectiveGatewayIdFromAssignment($default);
        }

        if ($gatewayId === null) {
            return null;
        }

        $gateway = PaymentGateway::query()->find($gatewayId);

        return $gateway !== null && $gateway->isReady() ? $gateway : null;
    }

    private function effectiveGatewayIdFromAssignment(?MajorProgramGatewayAssignment $assignment): ?int
    {
        if ($assignment === null) {
            return null;
        }

        return $assignment->failover_active ? $assignment->fallback_gateway_id : $assignment->gateway_id;
    }

    /** GET /payments/gateway-assignments. */
    public function list(): array
    {
        $default = MajorProgramGatewayAssignment::query()->whereNull('major_program_id')->first();
        $defaultGatewayId = $default?->gateway_id;

        $programs = MajorProgram::query()->orderBy('name')->get();
        $existing = MajorProgramGatewayAssignment::query()->whereNotNull('major_program_id')->get()->keyBy('major_program_id');

        $assignments = $programs->map(function (MajorProgram $program) use ($existing, $defaultGatewayId) {
            $row = $existing->get($program->id);

            return [
                'majorProgramId' => $program->id,
                'majorProgramName' => $program->name,
                'gatewayId' => $row?->gateway_id,
                'fallbackGatewayId' => $row?->fallback_gateway_id,
                'autoFailover' => (bool) ($row?->auto_failover ?? false),
                'effectiveGatewayId' => $this->effectiveGatewayIdFromAssignment($row) ?? $defaultGatewayId,
                'updatedBy' => $row?->updated_by !== null ? $this->userSummary($row->updatedBy) : null,
                'updatedAt' => $row?->updated_at?->toISOString(),
            ];
        })->values()->all();

        return ['defaultGatewayId' => $defaultGatewayId, 'assignments' => $assignments];
    }

    /** PUT /payments/gateway-assignments/{majorProgramId}. */
    public function setAssignment(int $majorProgramId, ?int $gatewayId, ?int $fallbackGatewayId, bool $autoFailover, string $reason, User $actor): MajorProgramGatewayAssignment
    {
        MajorProgram::query()->findOrFail($majorProgramId);

        $this->assertReadyAndSupported($gatewayId);
        $this->assertReadyAndSupported($fallbackGatewayId);

        if ($gatewayId !== null && $fallbackGatewayId !== null && $gatewayId === $fallbackGatewayId) {
            throw PaymentRoutingException::make('VALIDATION', 'The fallback gateway must be different from the primary gateway.', ['field' => 'fallbackGatewayId']);
        }
        if ($autoFailover && $fallbackGatewayId === null) {
            throw PaymentRoutingException::make('VALIDATION', 'A fallback gateway is required to enable auto-failover.', ['field' => 'fallbackGatewayId']);
        }

        /** @var MajorProgramGatewayAssignment $row */
        $row = MajorProgramGatewayAssignment::query()->firstOrNew(['major_program_id' => $majorProgramId]);
        $before = $this->effectiveGatewayIdFromAssignment($row->exists ? $row : null) ?? $this->defaultGatewayId();

        $unchanged = $row->exists
            && $row->gateway_id === $gatewayId
            && $row->fallback_gateway_id === $fallbackGatewayId
            && $row->auto_failover === $autoFailover;

        if ($unchanged) {
            return $row;
        }

        // Changing the primary clears any active failover state — the
        // admin's new choice always takes effect immediately, never left
        // shadowed by a stale flip.
        if ($row->gateway_id !== $gatewayId) {
            $row->failover_active = false;
        }

        $row->fill([
            'major_program_id' => $majorProgramId,
            'gateway_id' => $gatewayId,
            'fallback_gateway_id' => $fallbackGatewayId,
            'auto_failover' => $autoFailover,
            'updated_by' => $actor->id,
        ])->save();

        $after = $this->effectiveGatewayIdFromAssignment($row) ?? $this->defaultGatewayId();

        if ($before !== $after) {
            $this->writeHistory($majorProgramId, $before, $after, $reason, 'MANUAL', $actor->id);
        }

        $this->audit->log([
            'userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'MajorProgramGatewayAssignment', 'entityId' => $row->id,
            'newValues' => ['majorProgramId' => $majorProgramId, 'gatewayId' => $gatewayId, 'fallbackGatewayId' => $fallbackGatewayId, 'autoFailover' => $autoFailover, 'reason' => $reason],
        ]);

        return $row->fresh();
    }

    /** PUT /payments/gateway-assignments/default. */
    public function setDefault(?int $gatewayId, string $reason, User $actor): MajorProgramGatewayAssignment
    {
        $this->assertReadyAndSupported($gatewayId);

        if ($gatewayId === null) {
            // Every major program must have its OWN gatewayId (not null) for the default to be nullable.
            $missing = MajorProgram::query()
                ->whereNotIn('id', MajorProgramGatewayAssignment::query()->whereNotNull('major_program_id')->whereNotNull('gateway_id')->pluck('major_program_id'))
                ->exists();
            if ($missing) {
                throw PaymentRoutingException::make('DEFAULT_REQUIRED', 'The default gateway can only be cleared once every major program has its own gateway.');
            }
        }

        /** @var MajorProgramGatewayAssignment $row */
        $row = MajorProgramGatewayAssignment::query()->firstOrNew(['major_program_id' => null]);
        $before = $this->effectiveGatewayIdFromAssignment($row->exists ? $row : null);

        if ($row->exists && $row->gateway_id === $gatewayId) {
            return $row;
        }

        if ($row->gateway_id !== $gatewayId) {
            $row->failover_active = false;
        }

        $row->fill(['gateway_id' => $gatewayId, 'updated_by' => $actor->id])->save();

        $after = $this->effectiveGatewayIdFromAssignment($row);
        if ($before !== $after) {
            $this->writeHistory(null, $before, $after, $reason, 'MANUAL', $actor->id);
        }

        $this->audit->log([
            'userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'MajorProgramGatewayAssignment', 'entityId' => $row->id,
            'newValues' => ['majorProgramId' => null, 'gatewayId' => $gatewayId, 'reason' => $reason],
        ]);

        return $row->fresh();
    }

    /** GET /payments/gateway-assignments/history?majorProgramId=. */
    public function history(?int $majorProgramId): array
    {
        $query = GatewayAssignmentHistory::query()->with(['fromGateway', 'toGateway', 'changedBy'])->orderByDesc('changed_at')->limit(200);
        if ($majorProgramId !== null) {
            $query->where('major_program_id', $majorProgramId);
        }

        return $query->get()->map(fn (GatewayAssignmentHistory $h) => [
            'id' => $h->id,
            'majorProgramId' => $h->major_program_id,
            'fromGatewayId' => $h->from_gateway_id,
            'toGatewayId' => $h->to_gateway_id,
            'reason' => $h->reason,
            'trigger' => $h->trigger,
            'changedBy' => $h->changed_by !== null ? $this->userSummary($h->changedBy) : null,
            'changedAt' => $h->changed_at->toISOString(),
        ])->values()->all();
    }

    /** Auto-failover (ProgramGatewayHealthCheckJob) and its flip-back both land here. */
    public function writeHistory(?int $majorProgramId, ?int $fromGatewayId, ?int $toGatewayId, string $reason, string $trigger, ?int $changedBy): GatewayAssignmentHistory
    {
        return GatewayAssignmentHistory::query()->create([
            'major_program_id' => $majorProgramId,
            'from_gateway_id' => $fromGatewayId,
            'to_gateway_id' => $toGatewayId,
            'reason' => $reason,
            'trigger' => $trigger,
            'changed_by' => $changedBy,
            'changed_at' => now(),
        ]);
    }

    private function assertReadyAndSupported(?int $gatewayId): void
    {
        if ($gatewayId === null) {
            return;
        }

        $gateway = PaymentGateway::query()->find($gatewayId);
        if ($gateway === null) {
            throw PaymentRoutingException::make('VALIDATION', 'That gateway does not exist.', ['field' => 'gatewayId']);
        }
        if (! $gateway->isServerSupported()) {
            throw PaymentRoutingException::make('GATEWAY_NOT_SUPPORTED', "\"{$gateway->provider}\" has no server client yet and cannot be assigned.");
        }
        if (! $gateway->isReady()) {
            throw PaymentRoutingException::make('GATEWAY_NOT_READY', 'This gateway is disabled or missing a required credential.');
        }
    }

    private function defaultGatewayId(): ?int
    {
        return MajorProgramGatewayAssignment::query()->whereNull('major_program_id')->value('gateway_id');
    }

    private function userSummary(?User $user): ?array
    {
        return $user !== null ? ['id' => $user->id, 'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''))] : null;
    }
}
