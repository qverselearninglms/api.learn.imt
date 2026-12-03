<?php

namespace App\Modules\User\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'staffNumber' => $this->staff_number,
            'departmentId' => $this->department_id,
            'designation' => $this->designation,
            'jobTitle' => $this->job_title,
            'officeLocation' => $this->office_location,
            'officePhone' => $this->office_phone,
            'dateOfBirth' => optional($this->date_of_birth)?->toISOString(),
            'gender' => $this->gender,
            'nationality' => $this->nationality,
            'stateOfOrigin' => $this->state_of_origin,
            'isActive' => (bool) $this->is_active,
            'importedAt' => optional($this->imported_at)?->toISOString(),
            'createdAt' => optional($this->created_at)?->toISOString(),
            'updatedAt' => optional($this->updated_at)?->toISOString(),
            'user' => $this->whenLoaded('user', fn() => UserSummaryResource::make($this->user)->resolve()),
        ];
    }
}
