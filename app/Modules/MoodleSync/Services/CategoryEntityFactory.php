<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Program;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates — or links to an existing match — the Faculty / Department /
 * Program a Moodle category stands for, and turns that category's
 * placeholder AcademicUnit into the real mirror node. Shared by category
 * auto-map (MoodleCategoryAutoMapService) and the resolve endpoint's
 * `linkedEntity.create` shape, so both create entities the same way.
 *
 * "Link before create": an entity with the same name (case-insensitive) in
 * the same scope is reused instead of duplicated, so re-running auto-map
 * after a partial manual setup never creates a second "Computer Science".
 */
class CategoryEntityFactory
{
    /** Words dropped before building a code from a name ("School of Technology" → "TECH"). */
    private const CODE_STOPWORDS = ['of', 'and', 'the', 'for', 'in', 'school', 'faculty', 'department', 'dept', 'division', 'programme', 'programmes', 'program', 'programs', 'institute', 'studies'];

    /** Codes handed out during this run but not yet saved — so two siblings in one preview never get the same code. */
    private array $reserved = [];

    public function resetReservations(): void
    {
        $this->reserved = [];
    }

    /** Category name tidied for use as an entity name — see StructureProfile::normalizeName() ("(PT) 00 General Studies &amp; X" → "General Studies & X"). */
    public static function cleanName(string $name): string
    {
        return StructureProfile::normalizeName($name) ?: trim($name);
    }

    /** "Dept of Computer Sciences" → "Computer Sciences" — used to name programs after their department. */
    public static function departmentSubject(string $name): string
    {
        return trim(preg_replace('/^(dept\.?|department|school|faculty)\s+of\s+/i', '', self::cleanName($name))) ?: self::cleanName($name);
    }

    public function findFaculty(string $name, ?int $majorProgramId): ?Faculty
    {
        return Faculty::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->where(fn ($q) => $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'))
            ->first();
    }

    public function findDepartment(string $name, ?int $facultyId): ?Department
    {
        return Department::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->where('faculty_id', $facultyId) // null → "faculty_id IS NULL": never borrows another faculty's department
            ->first();
    }

    public function findProgram(string $name, ?int $departmentId): ?Program
    {
        return Program::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->where('department_id', $departmentId) // null → "department_id IS NULL", same reason as findDepartment()
            ->first();
    }

    /**
     * Builds a code from a name and makes it unique against the table and
     * this run's reservations: initials of the meaningful words, or the first
     * 4 letters of a single word, then a numeric suffix on collision
     * ("CS", "CS2", "CS3"…). faculties/departments.code are VARCHAR(10) and
     * globally unique; programs.code is VARCHAR(20) — the commonest cause of
     * a failed apply, which is why preview shows every code for review.
     *
     * @param 'faculties'|'departments'|'programs' $table
     */
    public function uniqueCode(string $base, string $table, int $maxLength): string
    {
        $base = substr(strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', $base)) ?: 'X', 0, $maxLength);

        $code = $base;
        $suffix = 1;
        while (in_array("$table:$code", $this->reserved, true) || DB::table($table)->where('code', $code)->exists()) {
            $suffix++;
            $code = substr($base, 0, $maxLength - strlen((string) $suffix)) . $suffix;
        }

        $this->reserved[] = "$table:$code";

        return $code;
    }

    public static function codeBase(string $name): string
    {
        $words = array_values(array_filter(
            preg_split('/[^A-Za-z]+/', self::cleanName($name)) ?: [],
            fn ($w) => $w !== '' && ! in_array(strtolower($w), self::CODE_STOPWORDS, true)
        ));

        if ($words === []) {
            return 'X';
        }

        return count($words) === 1 ? substr($words[0], 0, 4) : implode('', array_map(fn ($w) => $w[0], $words));
    }

    /** @param array{name: string, code?: string|null} $data */
    public function faculty(array $data, ?int $majorProgramId): Faculty
    {
        return $this->findFaculty($data['name'], $majorProgramId) ?? Faculty::query()->create([
            'name' => $data['name'],
            'code' => $data['code'] ?? $this->uniqueCode(self::codeBase($data['name']), 'faculties', 10),
            'major_program_id' => $majorProgramId,
            'is_active' => true,
        ]);
    }

    /** @param array{name: string, code?: string|null} $data */
    public function department(array $data, ?int $facultyId, ?int $majorProgramId, ?int $parentUnitId): Department
    {
        return $this->findDepartment($data['name'], $facultyId) ?? Department::query()->create([
            'faculty_id' => $facultyId,
            'major_program_id' => $majorProgramId,
            'parent_academic_unit_id' => $parentUnitId,
            'name' => $data['name'],
            'code' => $data['code'] ?? $this->uniqueCode(self::codeBase($data['name']), 'departments', 10),
            'is_active' => true,
        ]);
    }

    /**
     * @param array{name: string, code?: string|null, programCategory: string, degreeType: string, durationYears: int, minCreditUnits: int} $data
     */
    public function program(array $data, ?int $departmentId, ?int $majorProgramId, ?int $parentUnitId): Program
    {
        return $this->findProgram($data['name'], $departmentId) ?? Program::query()->create([
            'department_id' => $departmentId,
            'major_program_id' => $majorProgramId,
            'parent_academic_unit_id' => $parentUnitId,
            'name' => $data['name'],
            'code' => $data['code'] ?? $this->uniqueCode(self::codeBase($data['name']), 'programs', 20),
            'program_category' => $data['programCategory'],
            'degree_type' => $data['degreeType'],
            'duration_years' => $data['durationYears'],
            'min_credit_units' => $data['minCreditUnits'],
            'is_active' => true,
        ]);
    }

    /**
     * Nearest faculty / department / program above a unit, walking parent_id.
     *
     * @return array{facultyId: int|null, departmentId: int|null, programId: int|null}
     */
    public function ancestorEntityIds(?int $unitId): array
    {
        $found = ['facultyId' => null, 'departmentId' => null, 'programId' => null];
        $hops = 0;
        while ($unitId !== null && $hops++ < 30) {
            $unit = AcademicUnit::query()->find($unitId);
            if ($unit === null) {
                break;
            }
            $found['facultyId'] ??= $unit->faculty_id;
            $found['departmentId'] ??= $unit->department_id;
            $found['programId'] ??= $unit->program_id;
            $unitId = $unit->parent_id;
        }

        return $found;
    }

    /**
     * Makes $mapping's AcademicUnit the real mirror node for a category.
     *
     * Normal case: the placeholder unit is converted in place (type, link
     * column, parent, active). If the linked entity ALREADY has a mirror
     * unit (faculty/department/program_id are unique on academic_units), the
     * mapping is re-pointed to that unit instead, the placeholder's children
     * are moved onto it, and the placeholder is deleted — children first,
     * because academic_units.parent_id cascades on delete.
     *
     * @param array<string, mixed> $link e.g. ['faculty_id' => 4], ['level_id' => 2], ['term_number' => 1]
     * @throws \RuntimeException when that entity is already mirrored by a different Moodle category.
     */
    public function bindUnit(MoodleSyncCategory $mapping, string $typeCode, array $link, string $name, ?int $parentUnitId): AcademicUnit
    {
        $typeId = AcademicUnitType::query()->where('code', $typeCode)->value('id');
        $placeholder = $mapping->academicUnit;

        $uniqueColumn = collect(['faculty_id', 'department_id', 'program_id'])->first(fn ($c) => isset($link[$c]));
        $existing = $uniqueColumn !== null ? AcademicUnit::query()->where($uniqueColumn, $link[$uniqueColumn])->first() : null;

        if ($existing !== null && $existing->id !== $placeholder?->id) {
            $otherMapping = MoodleSyncCategory::query()->where('academic_unit_id', $existing->id)->where('id', '!=', $mapping->id)->first();
            if ($otherMapping !== null) {
                throw new \RuntimeException("'{$name}' is already linked to Moodle category {$otherMapping->moodle_category_id}.");
            }

            $existing->update(['type_id' => $typeId, 'is_active' => true, 'parent_id' => $existing->parent_id ?? $parentUnitId]);
            $mapping->update(['academic_unit_id' => $existing->id]);
            if ($placeholder !== null) {
                AcademicUnit::query()->where('parent_id', $placeholder->id)->update(['parent_id' => $existing->id]);
                $placeholder->delete();
            }

            return $existing->fresh();
        }

        $placeholder->update(array_merge(['type_id' => $typeId, 'name' => $name, 'parent_id' => $parentUnitId, 'is_active' => true], $link));

        return $placeholder->fresh();
    }
}
