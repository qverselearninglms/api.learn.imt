<?php

namespace App\Modules\Admission\Services;

use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionCycle;
use App\Models\Admission\AdmissionCycleRequirement;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Symfony\Component\HttpFoundation\Response;

/**
 * admission_module_missing_admission_cycle_feature.md. Real backing for
 * opening/closing admissions per academic session — see
 * ApplicationService::submit() for where this actually gates
 * POST /admissions/applications, which is the actual point of the feature.
 */
class AdmissionCycleService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, User $admin): AdmissionCycle
    {
        $cycle = AdmissionCycle::query()->create([
            'session_id' => $payload['sessionId'],
            'status' => 'DRAFT',
            'application_start_date' => $payload['applicationStartDate'],
            'application_end_date' => $payload['applicationEndDate'] ?? null,
            'late_application_allowed' => $payload['lateApplicationAllowed'] ?? false,
            'late_application_fee' => $payload['lateApplicationFee'] ?? null,
            'max_applications' => $payload['maxApplications'] ?? 0,
            'require_documents' => $payload['requireDocuments'] ?? true,
            'required_documents' => $payload['requiredDocuments'] ?? null,
            'notification_email' => $payload['notificationEmail'] ?? null,
            'instructions' => $payload['instructions'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AdmissionCycle', 'entityId' => $cycle->id, 'newValues' => $payload]);

        return $cycle;
    }

    /** @param array<string, mixed> $payload */
    public function update(AdmissionCycle $cycle, array $payload, User $admin): AdmissionCycle
    {
        $old = $cycle->only(['application_start_date', 'application_end_date', 'late_application_allowed', 'late_application_fee', 'max_applications', 'require_documents', 'required_documents', 'notification_email', 'instructions']);

        $updates = [];
        foreach ([
            'applicationStartDate' => 'application_start_date',
            'applicationEndDate' => 'application_end_date',
            'lateApplicationAllowed' => 'late_application_allowed',
            'lateApplicationFee' => 'late_application_fee',
            'maxApplications' => 'max_applications',
            'requireDocuments' => 'require_documents',
            'requiredDocuments' => 'required_documents',
            'notificationEmail' => 'notification_email',
            'instructions' => 'instructions',
        ] as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        $cycle->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionCycle', 'entityId' => $cycle->id, 'oldValues' => $old, 'newValues' => $payload]);

        return $cycle->fresh();
    }

    public function updateStatus(AdmissionCycle $cycle, string $status, User $admin): AdmissionCycle
    {
        $old = $cycle->only(['status']);
        $cycle->update(['status' => $status]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionCycle', 'entityId' => $cycle->id, 'oldValues' => $old, 'newValues' => ['status' => $status]]);

        return $cycle->fresh();
    }

    /**
     * Blocks deleting a cycle that's currently the live gate for a session
     * that already has real applications against it — exact guard is a
     * judgement call per the spec (no such guard existed before this
     * feature). A DRAFT/CLOSED cycle is never the active gate, so it's
     * always safe to delete regardless of application history.
     */
    public function delete(AdmissionCycle $cycle, User $admin): void
    {
        if ($cycle->status === 'OPEN') {
            $hasApplications = AdmissionApplication::query()->where('session_id', $cycle->session_id)->exists();
            abort_if($hasApplications, Response::HTTP_CONFLICT, 'This cycle is OPEN and its session already has applications — close it before deleting, so no in-flight application loses its gating context.');
        }

        $old = $cycle->only(['session_id', 'status']);
        $cycle->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'AdmissionCycle', 'entityId' => $cycle->id, 'oldValues' => $old]);
    }

    /** @param array<string, mixed> $payload */
    public function createRequirement(AdmissionCycle $cycle, array $payload, User $admin): AdmissionCycleRequirement
    {
        $requirement = AdmissionCycleRequirement::query()->create([
            'admission_cycle_id' => $cycle->id,
            'program_id' => $payload['programId'] ?? null,
            'min_age' => $payload['minAge'] ?? 0,
            'max_age' => $payload['maxAge'] ?? 0,
            'min_credits' => $payload['minCredits'] ?? 5,
            'required_subjects' => $payload['requiredSubjects'] ?? null,
            'description' => $payload['description'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AdmissionCycleRequirement', 'entityId' => $requirement->id, 'newValues' => $payload]);

        return $requirement;
    }

    public function deleteRequirement(AdmissionCycleRequirement $requirement, User $admin): void
    {
        $old = $requirement->only(['admission_cycle_id', 'program_id']);
        $requirement->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'AdmissionCycleRequirement', 'entityId' => $requirement->id, 'oldValues' => $old]);
    }
}
