<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'caScore' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'examScore' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
