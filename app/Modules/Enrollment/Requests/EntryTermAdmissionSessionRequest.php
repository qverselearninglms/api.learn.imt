<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /enrollments/entry-term/students/{studentId}/admission-session: sessionId null clears the correction. */
class EntryTermAdmissionSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sessionId' => ['present', 'nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
