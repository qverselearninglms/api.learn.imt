<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-10-08 — "Pull All from Moodle" stores every category, hidden ones
 * included, but the Categories list only shows the ones visible in Moodle
 * (a category under a hidden parent counts as hidden). ?includeHidden=1
 * returns them all.
 */
class CategoryPullVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $u = 'vis' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Vis', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    private function unit(): AcademicUnit
    {
        $typeId = AcademicUnitType::query()->first()?->id ?? AcademicUnitType::query()->create(['code' => 'TEST_TYPE_' . uniqid(), 'name' => 'Test'])->id;

        return AcademicUnit::query()->create(['type_id' => $typeId, 'name' => 'Unit ' . uniqid(), 'is_active' => true]);
    }

    public function test_hidden_categories_are_stored_but_not_listed(): void
    {
        [$shown, $hidden, $underHidden] = [$this->unit(), $this->unit(), $this->unit()];
        $base = random_int(700000, 799999);

        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('getCategories')->andReturn([
            ['id' => $base, 'name' => 'Visible', 'idnumber' => "unit:{$shown->id}", 'parent' => 0, 'path' => "/$base", 'visible' => 1],
            ['id' => $base + 1, 'name' => 'Hidden', 'idnumber' => "unit:{$hidden->id}", 'parent' => 0, 'path' => '/' . ($base + 1), 'visible' => 0],
            // Own flag says visible, but its parent is hidden → hidden in Moodle.
            ['id' => $base + 2, 'name' => 'Under hidden', 'idnumber' => "unit:{$underHidden->id}", 'parent' => $base + 1, 'path' => '/' . ($base + 1) . '/' . ($base + 2), 'visible' => 1],
        ]));

        $admin = $this->admin();
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/pull')->assertCreated()->assertJsonPath('data.hidden', 2);

        // All three are stored...
        $this->assertSame(3, MoodleSyncCategory::query()->whereBetween('moodle_category_id', [$base, $base + 2])->count());
        $this->assertFalse(MoodleSyncCategory::query()->where('moodle_category_id', $base + 2)->value('moodle_visible'));

        // ...but only the visible one is listed by default.
        $listed = collect($this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/categories')->assertOk()->json('data'))->pluck('moodleCategoryId');
        $this->assertContains($base, $listed);
        $this->assertNotContains($base + 1, $listed);
        $this->assertNotContains($base + 2, $listed);

        $all = collect($this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/categories?includeHidden=1')->assertOk()->json('data'))->pluck('moodleCategoryId');
        $this->assertContains($base + 1, $all);
        $this->assertContains($base + 2, $all);
    }
}
