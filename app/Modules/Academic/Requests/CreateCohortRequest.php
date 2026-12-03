<?php

namespace App\Modules\Academic\Requests;

use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Program Structure Depth, API_CONTRACTS.md §2. */
class CreateCohortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:200'],
            'startDate' => ['required', 'date'],
            'endDate' => ['required', 'date', 'after_or_equal:startDate'],
            'examWindowStart' => ['nullable', 'date'],
            'examWindowEnd' => ['nullable', 'date', 'after_or_equal:examWindowStart'],
            'capacity' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            if (! $this->filled('programId')) {
                return;
            }

            $program = Program::query()->find($this->input('programId'));
            if ($program !== null && $program->program_category !== 'CERTIFICATE') {
                throw new HttpException(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    "INVALID_PROGRAM_CATEGORY: Program {$program->id} ({$program->program_category}) is not a CERTIFICATE program — cohorts only apply to CERTIFICATE programs."
                );
            }

            if ($program !== null && $this->filled('code')) {
                $exists = \App\Models\Academic\Cohort::query()
                    ->where('program_id', $program->id)
                    ->where('code', $this->input('code'))
                    ->exists();
                if ($exists) {
                    $validator->errors()->add('code', 'A cohort with this code already exists for this program.');
                }
            }
        });
    }
}
