<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $staffId = $this->route('staff')?->id;

        return [
            'firstName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'middleName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lastName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phoneNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            'staffNumber' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('staff', 'staff_number')->ignore($staffId)],
            'departmentId' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'designation' => ['sometimes', 'string', 'max:100'],
            'jobTitle' => ['sometimes', 'string', 'max:100'],
            'officeLocation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'officePhone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'dateOfBirth' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', Rule::in(['MALE', 'FEMALE'])],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:60'],
            'stateOfOrigin' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $staffNumber = $this->input('staffNumber');

            if ($staffNumber !== null && DB::table('lecturers')->where('staff_number', $staffNumber)->exists()) {
                $validator->errors()->add('staffNumber', 'The staff number is already assigned to a lecturer profile.');
            }
        });
    }
}
