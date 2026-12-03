<?php

namespace Tests\Feature\User;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Production 2026-10-12: my-application.* was missing from the permissions
 * table, so applicants were locked out of /process-admission. The repair
 * migration re-adds missing catalogue permissions and grants only those.
 */
class SeedMissingPermissionsMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_10_12_000001_seed_missing_permissions.php');
        $migration->up();
    }

    private function roleHas(string $role, string $permission): bool
    {
        return DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', $role)->where('permissions.name', $permission)
            ->exists();
    }

    public function test_missing_permissions_are_restored_and_granted_to_their_roles(): void
    {
        DB::table('permissions')->whereIn('name', ['my-application.view', 'my-application.submit'])->delete();
        $this->assertFalse($this->roleHas('applicant', 'my-application.view'));

        $this->runMigration();

        foreach (['applicant', 'student', 'super_admin'] as $role) {
            $this->assertTrue($this->roleHas($role, 'my-application.view'), "$role lacks my-application.view");
            $this->assertTrue($this->roleHas($role, 'my-application.submit'), "$role lacks my-application.submit");
        }
        $this->assertFalse($this->roleHas('tutor', 'my-application.view'));
    }

    public function test_a_grant_an_admin_removed_is_not_given_back(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'profile.view')->value('id');
        $applicantId = DB::table('roles')->where('name', 'applicant')->value('id');
        DB::table('role_permissions')->where('role_id', $applicantId)->where('permission_id', $permissionId)->delete();
        $before = DB::table('permissions')->count();

        $this->runMigration();

        $this->assertFalse($this->roleHas('applicant', 'profile.view'));
        $this->assertSame($before, DB::table('permissions')->count());
    }
}
