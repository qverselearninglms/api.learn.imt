<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** ENROLLMENT_DRIFT.md §5 — reason: required, 5-500 characters. Shared by unenrol and dismiss. */
class DriftReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
