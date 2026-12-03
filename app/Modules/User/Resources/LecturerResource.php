<?php

namespace App\Modules\User\Resources;

use App\Models\User\Lecturer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LecturerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $onboardingProgress = $this->onboarding_progress ?? Lecturer::defaultOnboardingProgress();
        $majorProgram = $this->user?->userRoles
            ?->first(fn ($grant) => $grant->major_program_id !== null)
            ?->majorProgram;

        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'staffNumber' => $this->staff_number,
            'email' => $this->user?->email,
            'facultyId' => $this->department?->faculty_id,
            'facultyName' => $this->department?->faculty?->name,
            'departmentId' => $this->department_id,
            'departmentName' => $this->department?->name,
            'majorProgramId' => $majorProgram?->id,
            'majorProgramName' => $majorProgram?->name,
            'designation' => $this->designation,
            'specialization' => $this->specialization,
            'officeLocation' => $this->office_location,
            'officePhone' => $this->office_phone,
            'dateOfBirth' => optional($this->date_of_birth)?->toISOString(),
            'gender' => $this->gender,
            'nationality' => $this->nationality,
            'stateOfOrigin' => $this->state_of_origin,
            'qualifications' => $this->qualifications,
            'researchAreas' => $this->research_areas,
            'publications' => $this->publications,
            'bio' => $this->bio,
            'isActive' => (bool) $this->is_active,
            'onboardingProgress' => $onboardingProgress,
            'onboardingComplete' => ! in_array(false, $onboardingProgress, true),
            'importedAt' => optional($this->imported_at)?->toISOString(),
            'createdAt' => optional($this->created_at)?->toISOString(),
            'updatedAt' => optional($this->updated_at)?->toISOString(),
            // Assigned courses (2026-11-19), so admins see what a tutor teaches.
            'assignedCourses' => $this->whenLoaded('courseAssignments', fn () => $this->courseAssignments
                ->filter(fn ($a) => $a->offering !== null)
                ->map(fn ($a) => [
                    'offeringId' => $a->offering_id,
                    'role' => $a->role,
                    'courseCode' => $a->offering->course?->code,
                    'courseTitle' => $a->offering->course?->title,
                    'semester' => $a->offering->semester?->name,
                    'session' => $a->offering->semester?->academicSession?->name,
                    'semesterIsActive' => (bool) $a->offering->semester?->is_active,
                ])->values()->all()),
            'user' => $this->whenLoaded('user', fn() => UserSummaryResource::make($this->user)->resolve()),
        ];
    }
}
