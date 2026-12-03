<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /courses/offerings/generate: omit sessionId for every session that hasn't ended. */
class GenerateCurriculumOfferingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
