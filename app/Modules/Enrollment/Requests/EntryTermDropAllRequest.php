<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /enrollments/entry-term/drop-all: the screen's equivalent of `students:entry-term-registrations --apply`. */
class EntryTermDropAllRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
