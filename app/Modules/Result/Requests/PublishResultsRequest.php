<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublishResultsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            'courseOfferingIds' => ['nullable', 'array'],
            'courseOfferingIds.*' => ['integer', 'exists:course_offerings,id'],
        ];
    }
}
