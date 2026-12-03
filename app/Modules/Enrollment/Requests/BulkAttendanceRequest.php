<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'scheduleId' => ['required', 'integer', 'exists:class_schedules,id'],
            'attendanceDate' => ['required', 'date'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.studentId' => ['required', 'integer', 'exists:students,id'],
            'records.*.status' => ['required', 'in:present,absent,late,excused'],
            'records.*.remarks' => ['nullable', 'string'],
        ];
    }
}
