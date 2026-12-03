<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Academic\AcademicUnit;
use App\Models\MoodleSync\MoodleSyncCategory;

/**
 * BACKEND_DEVIATIONS A36 — which major program a Moodle category belongs to.
 * A MajorProgram owns one root AcademicUnit (academic_units.major_program_id);
 * a category belongs to the nearest such ancestor, found by walking its own
 * unit's parent chain and then the Moodle parent chain (same idea as
 * MoodleSyncService::resolveCourseCategoryContext()). Loaded once per call
 * (tens of rows), never per row.
 */
class CategoryMajorProgramResolver
{
    /** @var array<int, int|null>|null moodle_category_id => major program id */
    private ?array $byMoodleId = null;

    /** @var array<int, int|null> sync row id => major program id */
    private array $byRowId = [];

    private function load(): void
    {
        if ($this->byMoodleId !== null) {
            return;
        }

        $units = AcademicUnit::query()->get(['id', 'parent_id', 'major_program_id'])->keyBy('id');
        $cats = MoodleSyncCategory::query()->get(['id', 'moodle_category_id', 'parent_moodle_category_id', 'academic_unit_id']);
        $byMoodle = $cats->keyBy('moodle_category_id');

        $unitMajor = function (?int $unitId) use ($units): ?int {
            $hops = 0;
            while ($unitId !== null && isset($units[$unitId]) && $hops++ < 30) {
                if ($units[$unitId]->major_program_id !== null) {
                    return (int) $units[$unitId]->major_program_id;
                }
                $unitId = $units[$unitId]->parent_id;
            }

            return null;
        };

        $this->byMoodleId = [];
        foreach ($cats as $cat) {
            $found = null;
            $cursor = $cat;
            $hops = 0;
            while ($cursor !== null && $hops++ < 30) {
                $found = $unitMajor($cursor->academic_unit_id);
                if ($found !== null) {
                    break;
                }
                $cursor = $cursor->parent_moodle_category_id !== null ? $byMoodle->get($cursor->parent_moodle_category_id) : null;
            }
            $this->byMoodleId[(int) $cat->moodle_category_id] = $found;
            $this->byRowId[(int) $cat->id] = $found;
        }
    }

    public function forCategory(MoodleSyncCategory $category): ?int
    {
        $this->load();

        return $this->byRowId[$category->id] ?? null;
    }

    public function forMoodleCategoryId(int $moodleCategoryId): ?int
    {
        $this->load();

        return $this->byMoodleId[$moodleCategoryId] ?? null;
    }
}
