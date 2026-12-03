<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateLecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $lecturerId = $this->route('lecturer')?->id;

        return [
            'firstName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'middleName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lastName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phoneNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            'staffNumber' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('lecturers', 'staff_number')->ignore($lecturerId)],
            'departmentId' => ['sometimes', 'integer', 'exists:departments,id'],
            'designation' => ['sometimes', 'string', 'max:100'],
            'specialization' => ['sometimes', 'nullable', 'string', 'max:200'],
            'officeLocation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'officePhone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'dateOfBirth' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', Rule::in(['MALE', 'FEMALE'])],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:60'],
            'stateOfOrigin' => ['sometimes', 'nullable', 'string', 'max:50'],
            'qualifications' => ['sometimes', 'nullable', 'string'],
            'researchAreas' => ['sometimes', 'nullable', 'string'],
            'publications' => ['sometimes', 'nullable', 'string'],
            'bio' => ['sometimes', 'nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $staffNumber = $this->input('staffNumber');

            if ($staffNumber !== null && DB::table('staff')->where('staff_number', $staffNumber)->exists()) {
                $validator->errors()->add('staffNumber', 'The staff number is already assigned to a staff profile.');
            }
        });
    }
}
