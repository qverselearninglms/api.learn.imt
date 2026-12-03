<?php

namespace App\Modules\Admission\Services;

use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionFormField;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Multi-Program Platform §B, extended by Dynamic Admission (README §2A) —
 * admin CRUD for a FORM-group step's dynamic field definitions, now with
 * system-field binding, conditional visibility, live option sources, and
 * one level of nesting.
 */
class AdmissionFormFieldService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return Collection<int, AdmissionFormField> */
    public function list(AdmissionStepDefinition $step): Collection
    {
        return $step->fields()->whereNull('parent_field_id')->with('children')->orderBy('order')->get();
    }

    /** @param array<string, mixed> $payload */
    public function create(AdmissionStepDefinition $step, array $payload, User $admin): AdmissionFormField
    {
        // README §2A — system fields are seeded, not typed in by admins:
        // lockedRequired is copied from the catalog, never taken from the
        // request (an admin sending isRequired:false on a systemKey field
        // is exactly what CreateAdmissionFormFieldRequest's OPTIONS_REQUIRED
        // sibling check and UpdateAdmissionFormFieldRequest's
        // SYSTEM_FIELD_LOCKED guard exist to stop — but create() itself
        // still forces the true catalog value, belt-and-braces).
        $catalogEntry = isset($payload['systemKey']) ? SystemFieldCatalog::find($payload['systemKey']) : null;

        $field = AdmissionFormField::query()->create([
            'admission_step_definition_id' => $step->id,
            'key' => $payload['key'],
            'label' => $payload['label'],
            'type' => $payload['type'],
            'order' => $payload['order'],
            'is_required' => $catalogEntry['lockedRequired'] ?? ($payload['isRequired'] ?? false),
            'help_text' => $payload['helpText'] ?? null,
            'placeholder' => $payload['placeholder'] ?? null,
            'width' => $payload['width'] ?? 'FULL',
            'default_value' => $payload['defaultValue'] ?? null,
            'options' => $payload['options'] ?? null,
            'options_source' => $payload['optionsSource'] ?? null,
            'depends_on' => $payload['dependsOn'] ?? null,
            'validation' => $payload['validation'] ?? null,
            'repeatable' => $payload['repeatable'] ?? false,
            'is_active' => $payload['isActive'] ?? true,
            'system_key' => $payload['systemKey'] ?? null,
            'locked_required' => $catalogEntry['lockedRequired'] ?? false,
            'visible_when' => $payload['visibleWhen'] ?? null,
            'parent_field_id' => $payload['parentFieldId'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AdmissionFormField', 'entityId' => $field->id, 'newValues' => $payload]);

        return $field;
    }

    /** @param array<string, mixed> $payload */
    public function update(AdmissionFormField $field, array $payload, User $admin): AdmissionFormField
    {
        $old = $field->only(['label', 'order', 'is_required', 'help_text', 'options', 'validation', 'repeatable', 'is_active', 'visible_when']);

        $updates = [];
        foreach ([
            'label' => 'label',
            'order' => 'order',
            'isRequired' => 'is_required',
            'helpText' => 'help_text',
            'placeholder' => 'placeholder',
            'width' => 'width',
            'defaultValue' => 'default_value',
            'options' => 'options',
            'optionsSource' => 'options_source',
            'dependsOn' => 'depends_on',
            'validation' => 'validation',
            'repeatable' => 'repeatable',
            'isActive' => 'is_active',
            'visibleWhen' => 'visible_when',
        ] as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        $field->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionFormField', 'entityId' => $field->id, 'oldValues' => $old, 'newValues' => $payload]);

        return $field->fresh();
    }

    /**
     * README §3.7 — deleting a field/step with submitted answers is a
     * soft delete (isActive=false), history stays intact. A field with no
     * submitted answers anywhere is a genuine, harmless hard delete —
     * nothing references it yet.
     */
    public function delete(AdmissionFormField $field, User $admin): void
    {
        if ($field->locked_required) {
            throw new HttpException(Response::HTTP_CONFLICT, "SYSTEM_FIELD_LOCKED: '{$field->system_key}' is required and cannot be deleted.");
        }

        $old = $field->only(['admission_step_definition_id', 'key', 'label']);

        if ($this->hasSubmittedAnswers($field)) {
            $field->update(['is_active' => false]);
            $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionFormField', 'entityId' => $field->id, 'oldValues' => $old, 'newValues' => ['isActive' => false, 'note' => 'soft-deleted: has submitted answers']]);

            return;
        }

        $field->delete();
        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'AdmissionFormField', 'entityId' => $field->id, 'oldValues' => $old]);
    }

    private function hasSubmittedAnswers(AdmissionFormField $field): bool
    {
        $step = $field->step;
        if ($step === null) {
            return false;
        }

        // answers: {[stepKey]: {[fieldKey]: value}} — new submissions.
        // custom_fields: {[fieldKey]: value} — legacy submissions, flat.
        return AdmissionApplication::query()
            ->where(fn($q) => $q
                ->whereJsonContainsKey("answers->{$step->step_key}->{$field->key}")
                ->orWhereJsonContainsKey("custom_fields->{$field->key}"))
            ->exists();
    }
}
