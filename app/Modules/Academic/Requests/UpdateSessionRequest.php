<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $session = $this->route('session');
        $sessionId = $session?->id;

        return [
            // Major-Program Scoping, SCHEMA_CHANGES.md §2 — uniqueness is
            // (name, majorProgramId), matching CreateSessionRequest. Without
            // this scope, updating a session whose name matches a
            // same-named session under a DIFFERENT major program always
            // 422s, even when name is unchanged (B9, confirmed live
            // 2026-09-14: sessions #2 and #3 both legitimately named
            // "2026/2027" under different major programs).
            'name' => [
                'sometimes', 'string', 'max:20',
                Rule::unique('academic_sessions', 'name')
                    ->where(fn ($query) => $query->where('major_program_id', $session?->major_program_id))
                    ->ignore($sessionId),
            ],
            'startDate' => ['sometimes', 'date'],
            'endDate' => ['sometimes', 'date'],
            // 2026-11-25: the Sessions screen deactivates through this; it was ignored.
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
