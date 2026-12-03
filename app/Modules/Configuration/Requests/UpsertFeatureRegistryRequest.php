<?php

namespace App\Modules\Configuration\Requests;

use App\Models\Configuration\FeatureRegistry;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class UpsertFeatureRegistryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'max:50'],
            'label' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:50'],
            'dependencies' => ['nullable', 'array'],
            'dependencies.*' => ['string'],
            'defaultEnabled' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'key.required' => 'Key is required',
            'label.required' => 'Label is required',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $dependencies = $this->input('dependencies', []);
            if (! is_array($dependencies)) {
                return;
            }

            $activeKeys = FeatureRegistry::query()->pluck('key')->all();
            foreach ($dependencies as $i => $dependency) {
                if (! in_array($dependency, $activeKeys, true)) {
                    $validator->errors()->add("dependencies.$i", "Dependency '{$dependency}' does not exist in registry");
                }
            }
        });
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
