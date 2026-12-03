<?php

namespace App\Modules\User\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'admissionId' => $this->admission_id,
            'matricNumber' => $this->matric_number,
            // The old portal's reg number (2026-11-26), kept alongside the portal's matric number.
            'oldRegNumber' => $this->old_reg_number,
            'programId' => $this->program_id,
            // A28: the program's major program, echoed per record (null when the program has none).
            'majorProgramId' => $this->whenLoaded('program', fn () => $this->program?->major_program_id),
            'currentLevelId' => $this->current_level_id,
            // Program Structure Depth (added 2026-09-14) — populated
            // instead of currentLevelId for CERTIFICATE students.
            'currentCohortId' => $this->current_cohort_id,
            'entryMode' => $this->entry_mode,
            'modeOfStudy' => $this->mode_of_study,
            'admissionDate' => optional($this->admission_date)?->toISOString(),
            'graduationDate' => optional($this->graduation_date)?->toISOString(),
            'status' => $this->status,
            'currentCgpa' => $this->current_cgpa,
            'dateOfBirth' => optional($this->date_of_birth)?->toISOString(),
            'gender' => $this->gender,
            'nationality' => $this->nationality,
            'stateOfOrigin' => $this->state_of_origin,
            'lgaOfOrigin' => $this->lga_of_origin,
            'religion' => $this->religion,
            'bloodGroup' => $this->blood_group,
            'genotype' => $this->genotype,
            'maritalStatus' => $this->marital_status,
            'permanentAddress' => $this->permanent_address,
            'contactAddress' => $this->contact_address,
            'guardianName' => $this->guardian_name,
            'guardianPhone' => $this->guardian_phone,
            'guardianEmail' => $this->guardian_email,
            'guardianAddress' => $this->guardian_address,
            'passportPhoto' => $this->passport_photo,
            'importedAt' => optional($this->imported_at)?->toISOString(),
            'createdAt' => optional($this->created_at)?->toISOString(),
            'updatedAt' => optional($this->updated_at)?->toISOString(),

            // Nested relations
            'user' => $this->whenLoaded('user', fn () => UserSummaryResource::make($this->user)->resolve()),
            'program' => $this->whenLoaded('program', fn () => [
                'id' => $this->program->id,
                'name' => $this->program->name,
                'code' => $this->program->code,
                'degreeType' => $this->program->degree_type,
                'durationYears' => $this->program->duration_years,
            ]),
            'currentLevel' => $this->whenLoaded('currentLevel', fn () => [
                'id' => $this->currentLevel->id,
                'name' => $this->currentLevel->name,
                'numericValue' => $this->currentLevel->numeric_value,
            ]),
            'currentCohort' => $this->whenLoaded('currentCohort', fn () => $this->currentCohort !== null ? [
                'id' => $this->currentCohort->id,
                'code' => $this->currentCohort->code,
                'name' => $this->currentCohort->name,
                'status' => $this->currentCohort->status,
            ] : null),

            // B22 — department/faculty, working out the faculty from the academic-unit tree when
            // the program has no department (A25: a program can attach directly to a Faculty or
            // Major Program).
            $this->mergeWhen($this->relationLoaded('program'), fn () => \App\Modules\User\Services\StudentFacultyResolver::resolve($this->program)),
        ];
    }
}
