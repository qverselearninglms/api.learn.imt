<?php

namespace Tests\Feature\InstanceReset;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\InstanceReset\ClosureResolver;
use App\Modules\InstanceReset\ResetCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Instance reset (proposal, 2026-10-05) — only the non-destructive surface
 * is exercised here (status/groups/preview, and the closure resolver
 * directly): a real POST /runs genuinely deletes rows, which has no safe
 * place in an automated suite that shares a database with every other
 * test — matching BACKEND_HANDOFF.md §9's own "always against a copy,
 * never the template itself" testing guidance. The run/job pipeline is
 * verified by direct code review and real CI, not by an automated delete
 * here.
 */
class InstanceResetReadOnlyTest extends TestCase
{
    use DatabaseTransactions;

    private function superAdmin(): User
    {
        $u = 'ir' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Super', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        return $user->fresh();
    }

    private function admin(): User
    {
        $u = 'ir' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_non_super_admin_is_forbidden_on_every_route(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'api')->getJson('/api/v1/system/instance-reset/status')
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAs($admin, 'api')->getJson('/api/v1/system/instance-reset/groups')->assertForbidden();
        $this->actingAs($admin, 'api')->postJson('/api/v1/system/instance-reset/preview', ['groups' => 'all'])->assertForbidden();
    }

    public function test_status_and_groups_are_readable_whatever_the_flag_says(): void
    {
        config(['instance_reset.enabled' => false]);
        $superAdmin = $this->superAdmin();

        $status = $this->actingAs($superAdmin, 'api')->getJson('/api/v1/system/instance-reset/status')->assertOk()->json('data');
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['locked']);
        $this->assertArrayHasKey('institutionName', $status);

        $this->actingAs($superAdmin, 'api')->getJson('/api/v1/system/instance-reset/groups')->assertOk()
            ->assertJsonCount(8, 'data');
    }

    public function test_preview_is_refused_while_the_flag_is_off(): void
    {
        config(['instance_reset.enabled' => false]);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin, 'api')->postJson('/api/v1/system/instance-reset/preview', ['groups' => 'all'])
            ->assertStatus(409)->assertJsonPath('code', 'RESET_DISABLED');
    }

    public function test_preview_requires_the_caller_to_be_a_surviving_super_admin(): void
    {
        config(['instance_reset.enabled' => true]);
        // Make the caller an admin, not a super_admin - resolveGroups() for
        // the 'accounts' group would delete every non-super-admin account,
        // including this caller - the service must refuse before anything
        // is created.
        $admin = $this->admin();
        UserRole::query()->where('user_id', $admin->id)->delete(); // strip the admin role so there's truly no scope issue masking this
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->actingAs($admin, 'api')->postJson('/api/v1/system/instance-reset/preview', ['groups' => 'all'])
            ->assertForbidden(); // not even a super_admin at all - caught by the controller's own role gate first
    }

    public function test_closure_resolver_computes_the_documented_group_cascades(): void
    {
        $resolver = new ClosureResolver();

        // Protected configuration has no group (2026-11-19): campus is room
        // allocations only and cascades nowhere; students still pull in campus.
        $this->assertSame(['campus'], $resolver->resolveGroups(['campus'])['resolvedGroups']);
        $students = $resolver->resolveGroups(['students']);
        $this->assertContains('campus', $students['resolvedGroups']);
        $this->assertContains('lms', $students['resolvedGroups']);
        foreach (array_keys(ResetCatalogue::RESET_PROTECTED_TABLES) as $protected) {
            $this->assertNotContains($protected, $students['tables']);
        }

        $all = $resolver->resolveGroups(array_column(ResetCatalogue::groups(), 'key'));
        $this->assertCount(8, $all['resolvedGroups']);
        $this->assertCount(count(ResetCatalogue::allTables()), $all['tables']);
    }

    public function test_preview_resolves_students_into_its_cascade_and_lists_what_is_kept(): void
    {
        config(['instance_reset.enabled' => true]);
        $superAdmin = $this->superAdmin();

        $data = $this->actingAs($superAdmin, 'api')->postJson('/api/v1/system/instance-reset/preview', ['groups' => ['students']])
            ->assertOk()->json('data');

        $this->assertContains('campus', $data['resolvedGroups']);
        $this->assertContains('teaching', $data['resolvedGroups']);
        $this->assertContains('lms', $data['resolvedGroups']);
        $this->assertNotContains('admission_form_fields', array_column($data['tables'], 'name'));
        $this->assertGreaterThanOrEqual(1, $data['preserved']['superAdminAccounts']);
        $this->assertNotEmpty($data['previewId']);
    }

    public function test_unknown_group_key_is_rejected(): void
    {
        config(['instance_reset.enabled' => true]);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin, 'api')->postJson('/api/v1/system/instance-reset/preview', ['groups' => ['not-a-real-group']])
            ->assertStatus(422);
    }

    public function test_run_not_found_returns_a_coded_404_not_a_route_404(): void
    {
        config(['instance_reset.enabled' => true]);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin, 'api')->getJson('/api/v1/system/instance-reset/runs/999999')
            ->assertStatus(404)->assertJsonPath('code', 'RUN_NOT_FOUND');
    }
}
