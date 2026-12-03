<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /moodle-sync/categories/auto-map/preview — category auto-map (2026-10-09). */
class AutoMapPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['required', 'integer', 'exists:major_programs,id'],
        ];
    }
}
