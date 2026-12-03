<?php

namespace App\Modules\Catalogue\Services;

use App\Models\Academic\Faculty;
use App\Models\Academic\Program;
use Illuminate\Support\Collection;

/**
 * Public programme catalogue — PolyNek-API-SCHEMA/catalogue/API_CONTRACT.md.
 *
 * Read-only and unauthenticated: the public marketing site lists the
 * faculties and programmes an institution offers before a visitor signs in.
 * Only catalogue fields leave this service — no dean, email, phone, audit
 * columns or internal scoping ids.
 */
class PublicCatalogueService
{
    /**
     * Active faculties (by name) with their active programmes (by name).
     *
     * A programme belongs to a faculty either through its department
     * (programs.department_id → departments.faculty_id) or — when it has no
     * department — through the faculty's mirror node in the academic tree
     * (programs.parent_academic_unit_id → academic_units.faculty_id).
     *
     * @return list<array{id:int,name:string,code:string,description:?string,programs:list<array{id:int,name:string,code:string,programCategory:?string,durationYears:?int,departmentName:?string}>}>
     */
    public function faculties(): array
    {
        $faculties = Faculty::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'description']);

        if ($faculties->isEmpty()) {
            return [];
        }

        $facultyIds = $faculties->pluck('id')->all();
        $programsByFaculty = $this->programsViaDepartment($facultyIds)
            ->concat($this->programsViaAcademicUnit($facultyIds))
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->groupBy('catalogue_faculty_id');

        return $faculties->map(fn (Faculty $faculty) => [
            'id' => (int) $faculty->id,
            'name' => $faculty->name,
            'code' => $faculty->code,
            'description' => $faculty->description,
            'programs' => ($programsByFaculty->get($faculty->id) ?? collect())
                ->map(fn (Program $program) => [
                    'id' => (int) $program->id,
                    'name' => $program->name,
                    'code' => $program->code,
                    'programCategory' => $program->program_category,
                    'durationYears' => $program->duration_years === null ? null : (int) $program->duration_years,
                    'departmentName' => $program->department_name,
                ])
                ->values()
                ->all(),
        ])->values()->all();
    }

    /** @param list<int> $facultyIds */
    private function programsViaDepartment(array $facultyIds): Collection
    {
        return Program::query()
            ->join('departments', 'departments.id', '=', 'programs.department_id')
            ->where('programs.is_active', true)
            ->where('departments.is_active', true)
            ->whereIn('departments.faculty_id', $facultyIds)
            ->get([
                'programs.id',
                'programs.name',
                'programs.code',
                'programs.program_category',
                'programs.duration_years',
                'departments.faculty_id as catalogue_faculty_id',
                'departments.name as department_name',
            ]);
    }

    /** @param list<int> $facultyIds */
    private function programsViaAcademicUnit(array $facultyIds): Collection
    {
        return Program::query()
            ->join('academic_units', 'academic_units.id', '=', 'programs.parent_academic_unit_id')
            ->whereNull('programs.department_id')
            ->where('programs.is_active', true)
            ->whereIn('academic_units.faculty_id', $facultyIds)
            ->get([
                'programs.id',
                'programs.name',
                'programs.code',
                'programs.program_category',
                'programs.duration_years',
                'academic_units.faculty_id as catalogue_faculty_id',
            ])
            ->each(fn (Program $program) => $program->setAttribute('department_name', null));
    }
}
