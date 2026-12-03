<?php

namespace App\Modules\User\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'username' => $this->username,
            'firstName' => $this->first_name,
            'middleName' => $this->middle_name,
            'lastName' => $this->last_name,
            'phoneNumber' => $this->phone_number,
            'avatar' => $this->avatar,
            'isActive' => (bool) $this->is_active,
            'isVerified' => (bool) $this->is_verified,
            'deletedAt' => optional($this->deleted_at)?->toISOString(),
            'lastLoginAt' => optional($this->last_login_at)?->toISOString(),
            'importedAt' => optional($this->imported_at)?->toISOString(),
            'importedBy' => $this->imported_by,
            'createdAt' => optional($this->created_at)?->toISOString(),
            'roles' => $this->whenLoaded('roles', fn() => $this->roles->pluck('name')->values()->all()),
            'student' => $this->whenLoaded('student', function () {
                if ($this->student === null) {
                    return null;
                }

                return [
                    'id' => $this->student->id,
                    'matricNumber' => $this->student->matric_number,
                    'programId' => $this->student->program_id,
                    'currentLevelId' => $this->student->current_level_id,
                    'status' => $this->student->status,
                    'importedAt' => optional($this->student->imported_at)?->toISOString(),
                ];
            }),
            'lecturer' => $this->whenLoaded('lecturer', function () {
                if ($this->lecturer === null) {
                    return null;
                }

                return [
                    'id' => $this->lecturer->id,
                    'staffNumber' => $this->lecturer->staff_number,
                    'departmentId' => $this->lecturer->department_id,
                    'designation' => $this->lecturer->designation,
                    'importedAt' => optional($this->lecturer->imported_at)?->toISOString(),
                ];
            }),
            'staff' => $this->whenLoaded('staff', function () {
                if ($this->staff === null) {
                    return null;
                }

                return [
                    'id' => $this->staff->id,
                    'staffNumber' => $this->staff->staff_number,
                    'departmentId' => $this->staff->department_id,
                    'designation' => $this->staff->designation,
                    'jobTitle' => $this->staff->job_title,
                    'importedAt' => optional($this->staff->imported_at)?->toISOString(),
                ];
            }),
        ];
    }
}
