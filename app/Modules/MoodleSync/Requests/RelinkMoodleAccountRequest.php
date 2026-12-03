<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /moodle-sync/accounts/{userId}/link: the Moodle account to link this person to. */
class RelinkMoodleAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'moodleUserId' => ['required', 'integer', 'min:1'],
        ];
    }
}
