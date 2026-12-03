<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * B23 (found live 2026-09-28) — repairAcademicUnitHierarchy() had no
 * dry-run and trusted a crossed mapping unconditionally, risking moving
 * a MAJOR_PROGRAM root under one of its own descendants (a cycle) or an
 * unrelated node. This test exercises a real crossed-mapping shape
 * directly against the real service, not a mock.
 */
class RepairHierarchySafetyTest extends TestCase
{
    use DatabaseTransactions;

    private function unit(?int $parentId = null, ?int $majorProgramId = null): AcademicUnit
    {
        $typeId = AcademicUnitType::query()->first()?->id ?? AcademicUnitType::query()->create(['code' => 'TEST_TYPE_' . uniqid(), 'name' => 'Test'])->id;

        return AcademicUnit::query()->create(['type_id' => $typeId, 'parent_id' => $parentId, 'major_program_id' => $majorProgramId, 'name' => 'Unit ' . uniqid(), 'is_active' => true]);
    }

    private function admin(): User
    {
        $u = 'rep' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Repair', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_a_move_that_would_put_a_major_program_root_under_its_own_descendant_is_refused(): void
    {
        $service = app(MoodleSyncService::class);
        $admin = $this->admin();

        $majorProgram = MajorProgram::query()->create(['code' => 'MP' . uniqid(), 'name' => 'Test Major Program', 'is_active' => true]);
        $root = $this->unit(null, $majorProgram->id); // a real MAJOR_PROGRAM root
        $child = $this->unit($root->id); // e.g. "Second Semester", legitimately under the root

        [$rootCatId, $childCatId] = [random_int(900000, 999999), random_int(900000, 999999)];

        /** @var MoodleSyncCategory $rootMapping */
        $rootMapping = MoodleSyncCategory::query()->create(['academic_unit_id' => $root->id, 'moodle_category_id' => $rootCatId, 'moodle_category_name' => 'PART-TIME PROGRAMS', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);
        MoodleSyncCategory::query()->create(['academic_unit_id' => $child->id, 'moodle_category_id' => $childCatId, 'moodle_category_name' => 'Second Semester', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);
        // Crossed mapping: the root's own category row now (wrongly) names its own child as its Moodle parent — a cycle attempt.
        $rootMapping->update(['parent_moodle_category_id' => $childCatId]);

        $result = $service->repairAcademicUnitHierarchy($admin, dryRun: false);

        $this->assertNull($root->fresh()->parent_id, 'A MAJOR_PROGRAM root must never be moved by this repair.');
        $this->assertContains($root->id, array_column($result['skippedMajorProgram'], 'academicUnitId'));
    }

    public function test_dry_run_reports_the_fix_without_applying_it(): void
    {
        $service = app(MoodleSyncService::class);
        $admin = $this->admin();

        $parent = $this->unit();
        $child = $this->unit();
        [$parentCatId, $childCatId] = [random_int(900000, 999999), random_int(900000, 999999)];

        MoodleSyncCategory::query()->create(['academic_unit_id' => $parent->id, 'moodle_category_id' => $parentCatId, 'moodle_category_name' => 'Parent', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);
        MoodleSyncCategory::query()->create(['academic_unit_id' => $child->id, 'moodle_category_id' => $childCatId, 'moodle_category_name' => 'Child', 'parent_moodle_category_id' => $parentCatId, 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        $result = $service->repairAcademicUnitHierarchy($admin, dryRun: true);

        $this->assertTrue($result['dryRun']);
        $this->assertGreaterThanOrEqual(1, $result['wouldFix']);
        $this->assertNull($child->fresh()->parent_id, 'Dry run must not apply the change.');

        $service->repairAcademicUnitHierarchy($admin, dryRun: false);
        $this->assertSame($parent->id, $child->fresh()->parent_id);
    }

    public function test_a_real_cycle_between_two_non_major_program_units_is_refused(): void
    {
        $service = app(MoodleSyncService::class);
        $admin = $this->admin();

        $a = $this->unit();
        $b = $this->unit($a->id); // b is currently a's child
        [$aCatId, $bCatId] = [random_int(900000, 999999), random_int(900000, 999999)];

        MoodleSyncCategory::query()->create(['academic_unit_id' => $a->id, 'moodle_category_id' => $aCatId, 'moodle_category_name' => 'A', 'parent_moodle_category_id' => $bCatId, 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);
        MoodleSyncCategory::query()->create(['academic_unit_id' => $b->id, 'moodle_category_id' => $bCatId, 'moodle_category_name' => 'B', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        // A's Moodle parent is now B — but B is currently A's own child, so moving A under B would create a cycle.
        $result = $service->repairAcademicUnitHierarchy($admin, dryRun: false);

        $this->assertNull($a->fresh()->parent_id, 'A cycle-creating move must be refused, leaving parent_id untouched.');
        $this->assertContains($a->id, array_column($result['skippedWouldCreateCycle'], 'academicUnitId'));
    }
}
