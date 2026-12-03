<?php

namespace App\Modules\User\Services;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Program;

/**
 * B22 — a student's department and faculty, working out the faculty from the
 * academic-unit tree when the program has no department (a program can now
 * attach directly to a Faculty or a Major Program, skipping Department —
 * A25/Program.parentAcademicUnitId). Loaded once per request via the static
 * unit map, so a student list doesn't do one tree walk per row.
 */
class StudentFacultyResolver
{
    /** @var array<int, object{parent_id: ?int, faculty_id: ?int}>|null */
    private static ?array $units = null;

    /** @return array{department: array|null, faculty: array|null} */
    public static function resolve(?Program $program): array
    {
        if ($program === null) {
            return ['department' => null, 'faculty' => null];
        }

        $department = $program->relationLoaded('department') ? $program->department : $program->department()->first();
        if ($department instanceof Department) {
            $faculty = $department->relationLoaded('faculty') ? $department->faculty : $department->faculty()->first();

            return [
                'department' => ['id' => $department->id, 'name' => $department->name],
                'faculty' => $faculty instanceof Faculty ? ['id' => $faculty->id, 'name' => $faculty->name] : null,
            ];
        }

        // No department — walk the academic-unit tree from the program's own mirror node (or its
        // parentAcademicUnitId, for a program attached directly under a Faculty/Major Program)
        // up to the nearest ancestor that carries a faculty_id.
        $unit = $program->relationLoaded('academicUnit') ? $program->academicUnit : $program->academicUnit()->first();
        $startUnitId = $unit?->id ?? $program->parent_academic_unit_id;

        $facultyId = $startUnitId !== null ? self::walkForFacultyId($startUnitId) : null;
        $faculty = $facultyId !== null ? Faculty::query()->find($facultyId) : null;

        return [
            'department' => null,
            'faculty' => $faculty !== null ? ['id' => $faculty->id, 'name' => $faculty->name] : null,
        ];
    }

    private static function walkForFacultyId(int $unitId): ?int
    {
        self::$units ??= AcademicUnit::query()->get(['id', 'parent_id', 'faculty_id'])->keyBy('id')->all();

        $hops = 0;
        while ($unitId !== null && isset(self::$units[$unitId]) && $hops++ < 30) {
            $unit = self::$units[$unitId];
            if ($unit->faculty_id !== null) {
                return (int) $unit->faculty_id;
            }
            $unitId = $unit->parent_id;
        }

        return null;
    }
}
