<?php

namespace App\Modules\Admission\Requests;

use App\Models\Academic\Cohort;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Program Structure Depth, API_CONTRACTS.md §1 — levelId/sessionId are no
 * longer unconditionally required; which of levelId+sessionId vs cohortId
 * is required is resolved from the target Program's programCategory. See
 * validateProgramStructureFields() for the exact rule table.
 */
class CreateAdmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'applicationId' => ['required', 'integer', 'exists:admission_applications,id'],
            // Bug fixed 2026-09-17: admissionNumber is now generated
            // server-side (AdmissionOfferService::generateAdmissionNumber(),
            // the same safe pattern application_number already used) —
            // required+unique here meant the CLIENT was responsible for
            // guaranteeing uniqueness, which wasn't reliable under real
            // concurrent use ("The admission number has already been
            // taken." on a genuine, real submission). Still accepted, so
            // an unchanged frontend payload doesn't 422 on an unexpected
            // key, but no longer required or checked — the value is
            // ignored.
            'admissionNumber' => ['sometimes', 'nullable', 'string', 'max:30'],
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'levelId' => ['nullable', 'integer', 'exists:levels,id'],
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'cohortId' => ['nullable', 'integer', 'exists:cohorts,id'],
            'admissionDate' => ['required', 'date'],
            'admissionType' => ['required', 'string', 'max:20'],
            'expiryDate' => ['nullable', 'date', 'after:admissionDate'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (! $this->filled('programId')) {
                return;
            }

            $program = Program::query()->find($this->input('programId'));
            if ($program === null) {
                return; // exists:programs,id already reports this.
            }

            self::validateProgramStructureFields($program, $this->input('levelId'), $this->input('sessionId'), $this->input('cohortId'));
        });
    }

    /**
     * Shared with BulkCreateAdmissionRequest and AdmissionOfferService's
     * own defense-in-depth check (bulk items are validated as a whole
     * array up front, not per-item via this class). Throws directly
     * (HttpException, not $validator->errors()->add()) so the 422 body
     * leads with the real error code, matching this codebase's
     * established convention for these (PREVIEW_EXPIRED, MAPPING_STILL_
     * ACTIVE, etc.) rather than a generic Laravel validation error shape.
     */
    public static function validateProgramStructureFields(Program $program, ?int $levelId, ?int $sessionId, ?int $cohortId): void
    {
        $category = $program->program_category;

        $rules = match ($category) {
            'DEGREE', 'PART_TIME', 'POSTGRADUATE', 'NATIONAL_DIPLOMA', 'HIGHER_NATIONAL_DIPLOMA', 'DIPLOMA', 'SECONDARY_SCHOOL' => ['level' => true, 'session' => true, 'cohort' => false],
            'FOUNDATIONAL' => ['level' => false, 'session' => true, 'cohort' => false],
            'CERTIFICATE' => ['level' => false, 'session' => false, 'cohort' => true],
            default => ['level' => true, 'session' => true, 'cohort' => false],
        };

        $rejected = [];
        $missing = [];

        if ($rules['level'] && $levelId === null) {
            $missing[] = 'levelId';
        }
        if (! $rules['level'] && $levelId !== null) {
            $rejected[] = 'levelId';
        }
        if ($rules['session'] && $sessionId === null) {
            $missing[] = 'sessionId';
        }
        if (! $rules['session'] && $sessionId !== null) {
            $rejected[] = 'sessionId';
        }
        if ($rules['cohort'] && $cohortId === null) {
            $missing[] = 'cohortId';
        }
        if (! $rules['cohort'] && $cohortId !== null) {
            $rejected[] = 'cohortId';
        }

        if ($rejected !== [] || $missing !== []) {
            $required = collect($rules)->filter()->keys()->map(fn($k) => "{$k}Id")->implode('/');
            throw new HttpException(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                "INVALID_PROGRAM_STRUCTURE_FIELDS: Program {$program->id} ({$category}) requires {$required} — " .
                ($rejected !== [] ? 'unexpected: ' . implode(', ', $rejected) . '. ' : '') .
                ($missing !== [] ? 'missing: ' . implode(', ', $missing) . '.' : '')
            );
        }

        // README.md §4.D — Part-Time's entry-level floor, only meaningful
        // when levelId is actually in play for this category.
        if ($rules['level'] && $levelId !== null && $program->entry_level_id !== null) {
            $entryLevel = Level::query()->find($program->entry_level_id);
            $chosenLevel = Level::query()->find($levelId);
            if ($entryLevel !== null && $chosenLevel !== null && $chosenLevel->numeric_value < $entryLevel->numeric_value) {
                throw new HttpException(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    "INVALID_PROGRAM_STRUCTURE_FIELDS: Program {$program->id} does not accept admission offers below level {$entryLevel->numeric_value}."
                );
            }
        }

        if ($rules['cohort'] && $cohortId !== null) {
            $cohort = Cohort::query()->find($cohortId);
            if ($cohort !== null) {
                if ($cohort->program_id !== $program->id) {
                    throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "INVALID_PROGRAM_STRUCTURE_FIELDS: Cohort {$cohortId} does not belong to program {$program->id}.");
                }
                if ($cohort->status !== 'OPEN') {
                    throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "COHORT_NOT_OPEN: Cohort {$cohortId} ({$cohort->name}) is {$cohort->status} and no longer accepting new offers.");
                }
            }
        }
    }
}
