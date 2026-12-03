<?php

namespace App\Modules\InstanceReset\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PreviewResetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'groups' => ['required'],
        ];
    }

    /** @return list<string>|'all' */
    public function groupsInput(): array|string
    {
        $g = $this->input('groups');

        return $g === 'all' ? 'all' : (array) $g;
    }
}
