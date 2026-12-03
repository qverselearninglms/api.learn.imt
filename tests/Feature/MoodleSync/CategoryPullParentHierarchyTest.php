<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A41/B23 (found live 2026-09-23/28) — a category matched directly (by
 * idnumber or an already-known moodle_category_id) recorded its
 * parent_moodle_category_id on the mapping row but never propagated it
 * onto the real AcademicUnit.parent_id, so every synced node landed at
 * root regardless of its true Moodle nesting. Fixed in
 * MoodleSyncService::upsertCategoryMapping().
 */
class CategoryPullParentHierarchyTest extends TestCase
{
    use DatabaseTransactions;

    private function unit(?int $parentId = null): AcademicUnit
    {
        $typeId = AcademicUnitType::query()->first()?->id ?? AcademicUnitType::query()->create(['code' => 'TEST_TYPE_' . uniqid(), 'name' => 'Test'])->id;

        return AcademicUnit::query()->create(['type_id' => $typeId, 'parent_id' => $parentId, 'name' => 'Unit ' . uniqid(), 'is_active' => true]);
    }

    public function test_a_childs_parent_id_is_filled_from_the_already_synced_parent_mapping(): void
    {
        $service = app(MoodleSyncService::class);

        $parentUnit = $this->unit();
        $childUnit = $this->unit(); // starts with no parent_id, same as every real affected row

        // Parent category pulls first — matches the exact "updated"/"matched_by_idnumber" shape.
        $service->upsertCategoryMapping($parentUnit->id, ['id' => 100, 'name' => 'Part-Time Programmes', 'parent' => 0], false, null);

        // Child category pulls, naming 100 as its Moodle parent.
        $service->upsertCategoryMapping($childUnit->id, ['id' => 101, 'name' => 'Faculty of Natural Sciences', 'parent' => 100], false, null);

        $this->assertSame($parentUnit->id, $childUnit->fresh()->parent_id);
    }

    public function test_an_already_set_parent_id_is_never_overwritten_by_a_routine_repull(): void
    {
        $service = app(MoodleSyncService::class);

        $deliberateParent = $this->unit();
        $wrongMoodleParent = $this->unit();
        $child = $this->unit($deliberateParent->id); // an admin already manually re-parented this one

        MoodleSyncCategory::query()->create(['academic_unit_id' => $wrongMoodleParent->id, 'moodle_category_id' => 200, 'moodle_category_name' => 'x', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        $service->upsertCategoryMapping($child->id, ['id' => 201, 'name' => 'Child', 'parent' => 200], false, null);

        $this->assertSame($deliberateParent->id, $child->fresh()->parent_id, 'A routine pull must never overwrite an already-set parent_id.');
    }
}
