<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §4/§10 and
 * portal-laravel.zip's MirrorLegacyAcademicHierarchyCommand — adapted to
 * this app's actual schema rather than the reference's assumed one:
 * Level and Semester are NOT nested under Program here (Level is a flat
 * lookup, Semester belongs to AcademicSession — see
 * MoodleSyncService::pushHierarchy()'s existing docblock making the same
 * point), so both mirror in unparented; an admin re-parents them per
 * Program branch via the Structure Builder if a given deployment's
 * Moodle category tree needs that depth.
 *
 * Idempotent — firstOrCreate() throughout, safe to call more than once.
 * Single entry point (mirror()) used by both
 * MirrorLegacyAcademicHierarchyCommand (manual/dry-run invocation) and
 * migration ...000009 (this app's deploy.sh runs `php artisan migrate
 * --force` on every push with no manual step in between, so the
 * migration itself must safely mirror-then-finalize in one shot rather
 * than assuming an operator runs a separate command first).
 */
class AcademicUnitMirrorService
{
    private const TYPE_SEEDS = [
        'FACULTY' => 'Faculty',
        'DEPARTMENT' => 'Department',
        'PROGRAM' => 'Program',
        'LEVEL' => 'Level',
        'SEMESTER' => 'Semester',
    ];

    /**
     * @return array{faculties: int, departments: int, programs: int, levels: int, semesters: int, categoriesBackfilled: int, unmappedCategoryIds: array<int, int>}
     */
    public function mirror(): array
    {
        $typeIds = $this->ensureTypes();

        $facultyUnits = $this->mirrorFaculties($typeIds['FACULTY']);
        $departmentUnits = $this->mirrorDepartments($typeIds['DEPARTMENT'], $facultyUnits);
        $programUnits = $this->mirrorPrograms($typeIds['PROGRAM'], $departmentUnits);
        $levelCount = $this->mirrorLevels($typeIds['LEVEL']);
        $semesterCount = $this->mirrorSemesters($typeIds['SEMESTER']);
        [$backfilled, $unmapped] = $this->backfillMoodleSyncCategories();

        return [
            'faculties' => count($facultyUnits),
            'departments' => count($departmentUnits),
            'programs' => count($programUnits),
            'levels' => $levelCount,
            'semesters' => $semesterCount,
            'categoriesBackfilled' => $backfilled,
            'unmappedCategoryIds' => $unmapped,
        ];
    }

    /** @return array<string, int> code => AcademicUnitType id */
    private function ensureTypes(): array
    {
        $ids = [];
        foreach (self::TYPE_SEEDS as $code => $label) {
            $ids[$code] = AcademicUnitType::query()->firstOrCreate(['code' => $code], ['label' => $label])->id;
        }

        return $ids;
    }

    /** @return array<int, int> facultyId => academicUnitId */
    private function mirrorFaculties(int $typeId): array
    {
        $map = [];
        foreach (Faculty::query()->cursor() as $faculty) {
            $unit = AcademicUnit::query()->firstOrCreate(
                ['faculty_id' => $faculty->id],
                ['type_id' => $typeId, 'parent_id' => null, 'name' => $faculty->name]
            );
            $map[$faculty->id] = $unit->id;
        }

        return $map;
    }

    /**
     * @param array<int, int> $facultyUnits
     * @return array<int, int> departmentId => academicUnitId
     */
    private function mirrorDepartments(int $typeId, array $facultyUnits): array
    {
        $map = [];
        foreach (Department::query()->cursor() as $department) {
            $parentUnitId = $department->faculty_id ? ($facultyUnits[$department->faculty_id] ?? null) : null;

            $unit = AcademicUnit::query()->firstOrCreate(
                ['department_id' => $department->id],
                ['type_id' => $typeId, 'parent_id' => $parentUnitId, 'name' => $department->name]
            );
            if ($unit->parent_id !== $parentUnitId) {
                $unit->update(['parent_id' => $parentUnitId]);
            }
            $map[$department->id] = $unit->id;
        }

        return $map;
    }

    /**
     * @param array<int, int> $departmentUnits
     * @return array<int, int> programId => academicUnitId
     */
    private function mirrorPrograms(int $typeId, array $departmentUnits): array
    {
        $map = [];
        foreach (Program::query()->cursor() as $program) {
            // A program with no department (post-migration secondary-school
            // Streams etc.) uses parent_academic_unit_id instead, set by an
            // admin via the Structure Builder — not guessed here.
            $parentUnitId = $program->department_id
                ? ($departmentUnits[$program->department_id] ?? null)
                : $program->parent_academic_unit_id;

            $unit = AcademicUnit::query()->firstOrCreate(
                ['program_id' => $program->id],
                ['type_id' => $typeId, 'parent_id' => $parentUnitId, 'name' => $program->name]
            );
            if ($unit->parent_id !== $parentUnitId) {
                $unit->update(['parent_id' => $parentUnitId]);
            }
            $map[$program->id] = $unit->id;
        }

        return $map;
    }

    private function mirrorLevels(int $typeId): int
    {
        $count = 0;
        foreach (Level::query()->cursor() as $level) {
            AcademicUnit::query()->firstOrCreate(
                ['level_id' => $level->id, 'parent_id' => null],
                ['type_id' => $typeId, 'name' => $level->name]
            );
            $count++;
        }

        return $count;
    }

    private function mirrorSemesters(int $typeId): int
    {
        $count = 0;
        foreach (Semester::query()->cursor() as $semester) {
            AcademicUnit::query()->firstOrCreate(
                ['semester_id' => $semester->id],
                ['type_id' => $typeId, 'parent_id' => null, 'name' => $semester->name]
            );
            $count++;
        }

        return $count;
    }

    /**
     * @return array{0: int, 1: array<int, int>} [updatedCount, unmappedCategoryIds]
     */
    private function backfillMoodleSyncCategories(): array
    {
        if (!Schema::hasColumn('moodle_sync_categories', 'entity_type')) {
            // Already finalized (migration ...000009 already ran) — nothing left to backfill.
            return [0, []];
        }

        $rows = DB::table('moodle_sync_categories')->whereNull('academic_unit_id')->get();
        $updated = 0;
        $unmapped = [];

        foreach ($rows as $row) {
            $unit = AcademicUnit::query()
                ->when($row->entity_type === 'faculty', fn ($q) => $q->where('faculty_id', $row->entity_id))
                ->when($row->entity_type === 'department', fn ($q) => $q->where('department_id', $row->entity_id))
                ->when($row->entity_type === 'program', fn ($q) => $q->where('program_id', $row->entity_id))
                ->when($row->entity_type === 'level', fn ($q) => $q->where('level_id', $row->entity_id))
                ->when($row->entity_type === 'semester', fn ($q) => $q->where('semester_id', $row->entity_id))
                ->first();

            if ($unit === null) {
                $unmapped[] = $row->id;
                continue;
            }

            DB::table('moodle_sync_categories')->where('id', $row->id)->update(['academic_unit_id' => $unit->id]);
            $updated++;
        }

        return [$updated, $unmapped];
    }
}
