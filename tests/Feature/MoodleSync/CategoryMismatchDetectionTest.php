<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleReconcileService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * B23 (found live 2026-09-28) — the reconcile preview only ever compared
 * Moodle's state against a mapping row's own STORED metadata, never
 * against which PORTAL node the row was actually re-keyed to — so it had
 * no way to detect a mapping pointing at the wrong node in the first
 * place (the real incident this was found from). Fixed by adding a
 * MISMATCHED kind in MoodleReconcileService::diffCategories().
 */
class CategoryMismatchDetectionTest extends TestCase
{
    use DatabaseTransactions;

    private function unit(): AcademicUnit
    {
        $typeId = AcademicUnitType::query()->first()?->id ?? AcademicUnitType::query()->create(['code' => 'TEST_TYPE_' . uniqid(), 'name' => 'Test'])->id;

        return AcademicUnit::query()->create(['type_id' => $typeId, 'name' => 'Unit ' . uniqid(), 'is_active' => true]);
    }

    private function admin(): User
    {
        $u = 'rec' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Reconcile', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        return $user->fresh();
    }

    public function test_a_category_whose_idnumber_names_a_unit_mapped_to_a_different_category_is_reported_mismatched(): void
    {
        $unit = $this->unit();
        [$wrongCatId, $realCatId] = [random_int(900000, 999999), random_int(900000, 999999)];

        // $unit is currently (wrongly) mapped to $wrongCatId.
        MoodleSyncCategory::query()->create(['academic_unit_id' => $unit->id, 'moodle_category_id' => $wrongCatId, 'moodle_category_name' => 'Wrong Category', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        $this->mock(MoodleApiClient::class, function ($mock) use ($unit, $realCatId, $wrongCatId) {
            $mock->shouldReceive('getCategories')->andReturn([
                ['id' => $realCatId, 'name' => 'Real Category', 'parent' => 0, 'idnumber' => "unit:{$unit->id}"],
                ['id' => $wrongCatId, 'name' => 'Wrong Category', 'parent' => 0, 'idnumber' => ''],
            ]);
        });

        $service = app(MoodleReconcileService::class);
        $result = $service->preview('categories', $this->admin());

        $kinds = collect($result['changes'])->pluck('kind')->all();
        $this->assertContains('MISMATCHED', $kinds);

        $mismatch = collect($result['changes'])->firstWhere('kind', 'MISMATCHED');
        $this->assertSame($realCatId, $mismatch['moodleId']);
        $this->assertSame($wrongCatId, $mismatch['before']['moodleCategoryId']);
    }

    public function test_a_correctly_mapped_category_with_no_name_or_parent_change_reports_nothing(): void
    {
        $unit = $this->unit();
        $catId = random_int(900000, 999999);

        MoodleSyncCategory::query()->create(['academic_unit_id' => $unit->id, 'moodle_category_id' => $catId, 'moodle_category_name' => 'Same Name', 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        $this->mock(MoodleApiClient::class, function ($mock) use ($catId, $unit) {
            $mock->shouldReceive('getCategories')->andReturn([
                ['id' => $catId, 'name' => 'Same Name', 'parent' => 0, 'idnumber' => "unit:{$unit->id}"],
            ]);
        });

        $service = app(MoodleReconcileService::class);
        $result = $service->preview('categories', $this->admin());

        $thisUnitChanges = collect($result['changes'])->where('moodleId', $catId);
        $this->assertTrue($thisUnitChanges->isEmpty(), 'A correctly mapped, unchanged category must produce no finding at all.');
    }
}
