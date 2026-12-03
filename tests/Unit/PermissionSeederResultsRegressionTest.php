<?php

namespace Tests\Unit;

use App\Models\Auth\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * B13 item 1 (2026-09-26, SECURITY) — a production reseed re-granted
 * `results.submit` to TUTOR and `results.approve` to HOD, even though
 * ResultPermissions (the authoritative results.* catalog) never lists
 * either for those roles. Root cause: PermissionSeeder::
 * syncRolePermissions() ran a destructive Eloquent sync() from its own
 * stale hardcoded role list FIRST, and ResultPermissions::syncRoles()
 * ran after it using syncWithoutDetaching() — which can only ADD
 * permissions, never remove a stale one the first call already granted.
 * This test runs the real seeder (not a mock) and asserts the exact
 * regression condition can't recur.
 */
class PermissionSeederResultsRegressionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_seeding_never_grants_tutor_results_submit_or_hod_results_approve(): void
    {
        (new PermissionSeeder())->run();

        $tutor = Role::query()->where('name', 'tutor')->first();
        $hod = Role::query()->where('name', 'hod')->first();

        $this->assertNotNull($tutor);
        $this->assertNotNull($hod);

        $tutorPermissions = $tutor->permissions()->pluck('name')->all();
        $hodPermissions = $hod->permissions()->pluck('name')->all();

        $this->assertNotContains('results.submit', $tutorPermissions, 'Tutors grade only in Moodle — must never hold results.submit.');
        $this->assertNotContains('gradebook.manage', $tutorPermissions, 'Tutors must never hold gradebook.manage.');
        $this->assertNotContains('results.approve', $hodPermissions, 'HOD must never hold results.approve.');
        $this->assertNotContains('gradebook.manage', $hodPermissions, 'HOD must never hold gradebook.manage.');

        // The confirmed-correct shape (B13 item 1's own live check), so this also catches the opposite regression — losing a permission that should remain.
        $this->assertContains('gradebook.view', $tutorPermissions);
        $this->assertContains('results.export', $tutorPermissions);
        $this->assertContains('results.view', $tutorPermissions);
        $this->assertContains('results.submit', $hodPermissions);
    }
}
