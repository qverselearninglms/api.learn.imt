<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\Level;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** PATCH /academic/levels/{level}: rename and renumber a level (2026-11-14). */
class LevelUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = substr(md5(uniqid('', true)), 0, 6);
    }

    private function userWithRole(string $role): User
    {
        $user = User::query()->create(['email' => "{$role}{$this->u}@test.local", 'username' => "{$role}{$this->u}", 'first_name' => 'L', 'last_name' => $this->u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function level(string $name, int $number): Level
    {
        return Level::query()->create(['name' => $name, 'numeric_value' => $number]);
    }

    private function number(): int
    {
        return 90000 + random_int(1, 9000);
    }

    public function test_an_admin_renames_and_renumbers_a_level(): void
    {
        $level = $this->level("L{$this->u}", $n = $this->number());

        $res = $this->actingAs($this->userWithRole('admin'), 'api')
            ->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => "New{$this->u}", 'numericValue' => $n + 1]);

        $res->assertOk()
            ->assertJsonPath('data.id', $level->id)
            ->assertJsonPath('data.name', "New{$this->u}")
            ->assertJsonPath('data.numericValue', $n + 1);
        $this->assertDatabaseHas('levels', ['id' => $level->id, 'name' => "New{$this->u}", 'numeric_value' => $n + 1]);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'Level', 'entity_id' => $level->id, 'action' => 'UPDATE']);
    }

    public function test_a_partial_update_keeps_the_other_field_and_its_own_values_are_not_duplicates(): void
    {
        $level = $this->level("L{$this->u}", $n = $this->number());

        $this->actingAs($this->userWithRole('admin'), 'api')
            ->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => "L{$this->u}", 'numericValue' => $n])
            ->assertOk();
        $this->actingAs($this->userWithRole('super_admin'), 'api')
            ->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => "Only{$this->u}"])
            ->assertOk()
            ->assertJsonPath('data.numericValue', $n);
    }

    public function test_name_and_number_must_stay_unique(): void
    {
        $taken = $this->level("T{$this->u}", $n = $this->number());
        $level = $this->level("L{$this->u}", $n + 1);
        $as = $this->actingAs($this->userWithRole('admin'), 'api');

        $as->patchJson("/api/v1/academic/levels/{$level->id}", ['numericValue' => $taken->numeric_value])
            ->assertStatus(422)->assertJsonValidationErrors('numericValue');
        $as->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => $taken->name])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $as->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_mirror_nodes_still_named_after_the_level_are_renamed_with_it(): void
    {
        $level = $this->level("L{$this->u}", $this->number());
        $typeId = DB::table('academic_unit_types')->where('code', 'LEVEL')->value('id')
            ?? DB::table('academic_unit_types')->insertGetId(['code' => 'LEVEL', 'label' => 'Level']);
        $mirror = DB::table('academic_units')->insertGetId(['type_id' => $typeId, 'name' => "L{$this->u}", 'level_id' => $level->id, 'parent_id' => null]);
        $custom = DB::table('academic_units')->insertGetId(['type_id' => $typeId, 'name' => "Custom{$this->u}", 'level_id' => $level->id, 'parent_id' => null]);

        $this->actingAs($this->userWithRole('admin'), 'api')
            ->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => "New{$this->u}"])
            ->assertOk();

        $this->assertSame("New{$this->u}", DB::table('academic_units')->where('id', $mirror)->value('name'));
        $this->assertSame("Custom{$this->u}", DB::table('academic_units')->where('id', $custom)->value('name'));
    }

    public function test_only_admins_may_update_and_unknown_levels_404(): void
    {
        $level = $this->level("L{$this->u}", $this->number());

        $this->actingAs($this->userWithRole('student'), 'api')
            ->patchJson("/api/v1/academic/levels/{$level->id}", ['name' => "X{$this->u}"])
            ->assertForbidden();
        $this->actingAs($this->userWithRole('admin'), 'api')
            ->patchJson('/api/v1/academic/levels/999999999', ['name' => "X{$this->u}"])
            ->assertNotFound();
    }
}
