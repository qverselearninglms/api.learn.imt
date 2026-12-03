<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // 2026-11-13: admins can move a student to another programme (the
            // migration's placeholder "ODL General Studies" left students stuck).
            'programId' => ['sometimes', 'integer', 'exists:programs,id'],
            'currentLevelId' => ['sometimes', 'integer', 'exists:levels,id'],
            'modeOfStudy' => ['sometimes', Rule::in(['FULL_TIME', 'PART_TIME', 'SANDWICH', 'DISTANCE'])],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'GRADUATED', 'WITHDRAWN', 'SUSPENDED', 'RUSTICATED', 'DEFERRED'])],
            'contactAddress' => ['sometimes', 'string'],
            'permanentAddress' => ['sometimes', 'string'],
            'guardianName' => ['sometimes', 'string', 'max:200'],
            'guardianPhone' => ['sometimes', 'string', 'max:20'],
            'guardianEmail' => ['sometimes', 'nullable', 'email', 'max:255'],
            'guardianAddress' => ['sometimes', 'string'],
            'phoneNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
