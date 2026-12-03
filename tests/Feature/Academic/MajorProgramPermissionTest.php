<?php

namespace Tests\Feature\Academic;

use App\Models\Auth\Permission;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MajorProgramPermissionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_admin_role_receives_the_major_program_permission(): void
    {
        $admin = Role::query()->firstOrCreate(['name' => 'admin'], ['description' => 'Administrator']);
        $permission = Permission::query()->where('name', 'major-programs.manage')->firstOrFail();

        $this->assertTrue($admin->permissions()->whereKey($permission->id)->exists());
    }

    public function test_a_role_with_major_programs_manage_can_create_a_major_program(): void
    {
        [$user, $role] = $this->userWithPermission();
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

        $this->actingAs($user, 'api')
            ->postJson('/api/v1/academic/major-programs', [
                'code' => 'PERM-' . strtoupper(substr(md5((string) $user->id), 0, 6)),
                'name' => 'Permission Managed Program',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Permission Managed Program');
    }

    public function test_a_role_without_major_programs_manage_cannot_create_a_major_program(): void
    {
        $user = User::query()->create([
            'email' => 'major-program-denied-' . uniqid() . '@test.local',
            'username' => 'mpd' . substr(md5(uniqid()), 0, 10),
            'first_name' => 'Permission',
            'last_name' => 'Denied',
            'password_hash' => bcrypt('x'),
        ]);
        $role = Role::query()->firstOrCreate(['name' => 'major_program_viewer'], ['description' => 'No major-program management']);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

        $this->actingAs($user, 'api')
            ->postJson('/api/v1/academic/major-programs', ['code' => 'DENIED', 'name' => 'Denied Program'])
            ->assertForbidden();
    }

    /** @return array{User, Role} */
    private function userWithPermission(): array
    {
        $user = User::query()->create([
            'email' => 'major-program-allowed-' . uniqid() . '@test.local',
            'username' => 'mpa' . substr(md5(uniqid()), 0, 10),
            'first_name' => 'Permission',
            'last_name' => 'Granted',
            'password_hash' => bcrypt('x'),
        ]);
        $role = Role::query()->firstOrCreate(['name' => 'major_program_manager'], ['description' => 'Can manage major programs']);
        $permission = Permission::query()->firstOrCreate(
            ['name' => 'major-programs.manage'],
            [
                'resource' => 'major-programs',
                'action' => 'manage',
                'module' => 'academics',
                'description' => 'Create, update, or delete institution-level major programs',
            ]
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        return [$user, $role];
    }
}
