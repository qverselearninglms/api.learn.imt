<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Program Structure Depth, API_CONTRACTS.md §2 — POST /academic/cohorts/:id/transition. */
class TransitionCohortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:OPEN,IN_PROGRESS,EXAM_WINDOW,CLOSED,CERTIFIED,CANCELLED'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
