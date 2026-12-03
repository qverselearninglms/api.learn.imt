<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Multi-Structure Portal restructure, api-v2.md §"Moodle Category Sync".
 * parentMoodleCategoryId is no longer accepted here — the parent is
 * derived automatically from the AcademicUnit's own parent_id, which is
 * what makes push-subtree possible without the caller re-stating the
 * hierarchy on every call.
 */
class PushCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'academicUnitId' => ['required', 'integer', 'exists:academic_units,id'],
        ];
    }
}
