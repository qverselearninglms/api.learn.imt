<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdjustmentBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:ADD_MARKS,SET_MISSING'],
            'component' => ['required', 'in:CA,EXAM'],
            'value' => ['required', 'numeric', 'between:-100,100'],
            'target' => ['required', 'in:ALL,BELOW_TOTAL,SELECTED,MISSING_ONLY'],
            'targetParams' => ['nullable', 'array'],
            'targetParams.belowTotal' => ['required_if:target,BELOW_TOTAL', 'numeric', 'between:0,100'],
            'targetParams.studentIds' => ['required_if:target,SELECTED', 'array', 'min:1'],
            'targetParams.studentIds.*' => ['integer'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
