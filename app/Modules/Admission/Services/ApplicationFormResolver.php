<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\Program;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionFormField;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\Document\ApplicationDocument;
use App\Modules\Document\Services\DocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Dynamic Admission, API_CONTRACTS.md §3.4-3.6. The generic, config-driven
 * counterpart to ApplicationService's hardcoded submit() field list —
 * engaged ONLY when the caller sends the new `answers[stepKey][fieldKey]`
 * payload shape (README §5's transition rule: the old flat multipart
 * keys keep working, unchanged, when `answers` is absent — see
 * ApplicationService::submit()'s own branch). Every systemKey this app
 * has ever seeded binds to the exact same column the old hardcoded path
 * already wrote, so a submission through this path and one through the
 * old path produce identical stored data for any field an admin hasn't
 * touched.
 */
class ApplicationFormResolver
{
    /**
     * @param array<string, array<string, mixed>> $answers {[stepKey]: {[fieldKey]: value}}
     * @param array<string, mixed> $files {[stepKey.fieldKey]: UploadedFile|UploadedFile[]}
     * @param array<string, mixed> $legacyFiles {[fieldKey]: UploadedFile|UploadedFile[]} — bound
     *   system file fields (passport, first_school_leaving, o_level,
     *   first_sitting_result, second_sitting_result), which the frontend
     *   deliberately still sends at their old flat multipart key even when
     *   `answers` is also present (see ApplicationService::legacyBoundFiles()'s
     *   docblock for the full story) — only ever consulted for a FILE-type
     *   field whose system_key is set, never for a genuinely unbound one.
     * @return array{columns: array<string, mixed>, unboundAnswers: array, snapshot: array, documents: list<array{file: UploadedFile, documentType: string}>}
     */
    public function resolve(int $programId, array $answers, array $files, array $legacyFiles = []): array
    {
        // A23 — explicit, matching AdmissionStageProgressService::resolve()'s
        // own pattern: resolveEffective() no longer auto-derives
        // majorProgramId from programId itself, so an applicant's form
        // (like their process stages) only resolves through their major
        // program's own scoped steps, never falling back to programCategory
        // or the institution default, once their program belongs to one.
        $majorProgramId = Program::query()->where('id', $programId)->value('major_program_id');
        $steps = app(AdmissionStepService::class)->resolveEffective('FORM', $programId, $majorProgramId);

        $columns = [];
        $unboundAnswers = [];
        $snapshotSteps = [];
        $pendingDocuments = [];
        $resolvedByKey = []; // flat key => value, for visibleWhen evaluation across the whole form

        foreach ($steps as $step) {
            $step->loadMissing(['fields' => fn($q) => $q->where('is_active', true)->where('parent_field_id', null)->orderBy('order')]);

            $snapshotFields = [];

            foreach ($step->fields as $field) {
                $visible = $this->isVisible($field->visible_when, $resolvedByKey);
                $rawValue = $answers[$step->step_key][$field->key] ?? null;
                $fileValue = $files["{$step->step_key}.{$field->key}"]
                    ?? ($field->system_key !== null ? ($legacyFiles[$field->key] ?? null) : null);

                if (! $visible) {
                    $snapshotFields[] = $this->snapshotField($field, null, null, false);

                    continue;
                }

                if ($field->type === 'FILE') {
                    if ($field->is_required && $fileValue === null) {
                        throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode(['errors' => ["{$step->step_key}.{$field->key}" => ["The field '{$field->label}' is required."]]]));
                    }
                    if ($fileValue !== null) {
                        $this->collectFiles($fileValue, $field, $step, $pendingDocuments);
                    }
                    $resolvedByKey[$field->key] = $fileValue !== null;
                    $snapshotFields[] = $this->snapshotField($field, null, $fileValue !== null ? 'Uploaded' : null, true);

                    continue;
                }

                if ($field->is_required && ($rawValue === null || $rawValue === '')) {
                    throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode(['errors' => ["{$step->step_key}.{$field->key}" => ["The field '{$field->label}' is required."]]]));
                }

                $this->validateValue($field, $rawValue, $step);

                $resolvedByKey[$field->key] = $rawValue;

                if ($rawValue !== null) {
                    if ($field->system_key !== null) {
                        $catalogEntry = SystemFieldCatalog::find($field->system_key);
                        $column = $catalogEntry['column'] ?? null;
                        if ($column !== null && ! in_array($column, ['documents', 'programChoice'], true)) {
                            $columns[$column] = $rawValue;
                        }
                    } else {
                        $unboundAnswers[$step->step_key][$field->key] = $rawValue;
                    }
                }

                $snapshotFields[] = $this->snapshotField($field, $rawValue, $this->displayValue($field, $rawValue), true);
            }

            $snapshotSteps[] = ['key' => $step->step_key, 'label' => $step->label, 'fields' => $snapshotFields];
        }

        return [
            'columns' => $columns,
            'unboundAnswers' => $unboundAnswers === [] ? null : $unboundAnswers,
            'snapshot' => ['version' => 1, 'steps' => $snapshotSteps],
            'documents' => $pendingDocuments,
        ];
    }

    private function collectFiles(mixed $fileValue, AdmissionFormField $field, AdmissionStepDefinition $step, array &$pendingDocuments): void
    {
        $documentType = $field->system_key ?? $field->key;

        if (is_array($fileValue)) {
            foreach ($fileValue as $i => $one) {
                if ($one instanceof UploadedFile) {
                    $pendingDocuments[] = ['file' => $one, 'documentType' => $field->repeatable ? 'other' : $documentType, 'key' => "{$field->key}_{$i}"];
                }
            }

            return;
        }

        if ($fileValue instanceof UploadedFile) {
            $pendingDocuments[] = ['file' => $fileValue, 'documentType' => $documentType, 'key' => $field->key];
        }
    }

    /** @param array<string, mixed> $rules basic subset of validation — full parity with the old hardcoded path's rules, not every conceivable rule. */
    private function validateValue(AdmissionFormField $field, mixed $value, AdmissionStepDefinition $step): void
    {
        if ($value === null) {
            return;
        }

        $rules = $field->validation ?? [];
        $label = $field->label;
        $errorKey = "{$step->step_key}.{$field->key}";

        $fail = function (string $message) use ($errorKey) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, json_encode(['errors' => [$errorKey => [$message]]]));
        };

        if (in_array($field->type, ['TEXT', 'TEXTAREA', 'NUMBER'], true)) {
            $len = is_numeric($value) ? (float) $value : strlen((string) $value);
            if (isset($rules['minLength']) && strlen((string) $value) < $rules['minLength']) {
                $fail("The field '{$label}' is too short.");
            }
            if (isset($rules['maxLength']) && strlen((string) $value) > $rules['maxLength']) {
                $fail("The field '{$label}' is too long.");
            }
            if (isset($rules['min']) && $len < $rules['min']) {
                $fail("The field '{$label}' is below the minimum.");
            }
            if (isset($rules['max']) && $len > $rules['max']) {
                $fail("The field '{$label}' exceeds the maximum.");
            }
            if (isset($rules['pattern']) && ! preg_match('#' . $rules['pattern'] . '#', (string) $value)) {
                $fail("The field '{$label}' is not in the expected format.");
            }
        }

        if (in_array($field->type, ['SELECT', 'RADIO'], true) && $field->options !== null) {
            $allowed = collect($field->options)->pluck('value')->all();
            if (! in_array($value, $allowed, true)) {
                $fail("The field '{$label}' has an invalid selection.");
            }
        }
    }

    /** @param array<string, mixed>|null $condition @param array<string, mixed> $resolved */
    private function isVisible(?array $condition, array $resolved): bool
    {
        if ($condition === null) {
            return true;
        }

        if (isset($condition['all'])) {
            return collect($condition['all'])->every(fn($c) => $this->isVisible($c, $resolved));
        }
        if (isset($condition['any'])) {
            return collect($condition['any'])->contains(fn($c) => $this->isVisible($c, $resolved));
        }

        $value = $resolved[$condition['field']] ?? null;

        return match ($condition['op']) {
            'equals' => $value == $condition['value'],
            'notEquals' => $value != $condition['value'],
            'in' => in_array($value, (array) $condition['value'], true),
            'notIn' => ! in_array($value, (array) $condition['value'], true),
            'isTrue' => (bool) $value === true || $value === '1' || $value === 1,
            'isFalse' => (bool) $value === false || $value === '0' || $value === 0 || $value === null,
            'isEmpty' => $value === null || $value === '',
            'isNotEmpty' => $value !== null && $value !== '',
            default => true,
        };
    }

    private function displayValue(AdmissionFormField $field, mixed $value): mixed
    {
        if (in_array($field->type, ['SELECT', 'RADIO', 'MULTISELECT'], true) && $field->options !== null) {
            $match = collect($field->options)->firstWhere('value', $value);

            return $match['label'] ?? $value;
        }
        if ($field->type === 'BOOLEAN') {
            return $value ? 'Yes' : 'No';
        }

        return $value;
    }

    private function snapshotField(AdmissionFormField $field, mixed $value, mixed $displayValue, bool $visible): array
    {
        return [
            'key' => $field->key, 'label' => $field->label, 'type' => $field->type,
            'systemKey' => $field->system_key, 'value' => $value, 'displayValue' => $displayValue, 'visible' => $visible,
        ];
    }
}
