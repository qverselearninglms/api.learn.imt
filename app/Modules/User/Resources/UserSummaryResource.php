<?php

namespace App\Modules\User\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserSummaryResource extends JsonResource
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
            // B30 item 16 (2026-09-29) — missing here (unlike the top-level
            // UserResource), so a soft-deleted user nested under a
            // Student/Lecturer/Staff record looked indistinguishable from
            // an active one; the frontend was falling back to sniffing the
            // `@deleted.local` email pattern instead.
            'deletedAt' => optional($this->deleted_at)?->toISOString(),
            'lastLoginAt' => optional($this->last_login_at)?->toISOString(),
            'createdAt' => optional($this->created_at)?->toISOString(),
        ];
    }
}
