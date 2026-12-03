<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddPrerequisiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'prerequisiteId' => ['required', 'integer', 'exists:courses,id'],
        ];
    }
}
