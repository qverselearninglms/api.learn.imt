<?php

namespace App\Modules\Configuration\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class UpdateFeatureFlagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'flags' => ['required', 'array', 'min:1'],
            'flags.*' => ['boolean'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'error' => 'Validation failed',
            'fieldErrors' => collect($validator->errors()->messages())->map(fn (array $messages) => $messages[0])->all(),
        ], 400));
    }
}
