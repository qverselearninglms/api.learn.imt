<?php

namespace Tests\Feature\Configuration;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Configuration\FeatureFlag;
use App\Models\Configuration\FeatureRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FeatureFlagTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $role): User
    {
        $u = $role.substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create([
            'email' => "$u@test.local",
            'username' => $u,
            'first_name' => 'Test',
            'last_name' => 'User',
            'password_hash' => bcrypt('x'),
        ]);
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('name', $role)->value('id'),
        ]);

        return $user->fresh();
    }

    private function registry(array $attrs = []): FeatureRegistry
    {
        $key = 'flag_feat_'.substr(md5(uniqid('', true)), 0, 8);

        return FeatureRegistry::query()->create(array_merge([
            'key' => $key,
            'label' => 'Test Feature',
            'category' => 'test',
            'dependencies' => [],
            'default_enabled' => false,
        ], $attrs));
    }

    // ── GET /portal-settings/features ────────────────────────────────────────

    public function test_index_requires_authentication(): void
    {
        $this->getJson('/api/v1/portal-settings/features')->assertUnauthorized();
    }

    public function test_index_is_readable_by_any_authenticated_role(): void
    {
        foreach (['student', 'admin', 'staff'] as $role) {
            $user = $this->user($role);

            $this->actingAs($user, 'api')
                ->getJson('/api/v1/portal-settings/features')
                ->assertOk()
                ->assertJsonStructure(['flags']);
        }
    }

    public function test_index_returns_a_flag_for_every_active_registry_item(): void
    {
        $admin = $this->user('admin');
        $a = $this->registry(['default_enabled' => true]);
        $b = $this->registry(['default_enabled' => false]);

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/features')
            ->assertOk();

        $flags = $response->json('flags');
        $this->assertArrayHasKey($a->key, $flags);
        $this->assertArrayHasKey($b->key, $flags);
        $this->assertTrue($flags[$a->key]);
        $this->assertFalse($flags[$b->key]);
    }

    public function test_index_uses_flag_row_state_over_registry_default(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry(['default_enabled' => true]);
        FeatureFlag::query()->create(['feature' => $feature->key, 'enabled' => false]);

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/features')
            ->assertOk();

        $this->assertFalse($response->json("flags.{$feature->key}"));
    }

    public function test_index_excludes_flags_for_soft_deleted_registry_entries(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();
        $feature->delete();

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/features')
            ->assertOk();

        $this->assertArrayNotHasKey($feature->key, $response->json('flags'));
    }

    // ── POST /portal-settings/features ───────────────────────────────────────

    public function test_update_requires_authentication(): void
    {
        $this->postJson('/api/v1/portal-settings/features', ['flags' => []])->assertUnauthorized();
    }

    public function test_update_requires_super_admin_role(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/features', ['flags' => [$feature->key => true]])
            ->assertForbidden();
    }

    public function test_update_persists_flag_states(): void
    {
        $superAdmin = $this->user('super_admin');
        $a = $this->registry(['default_enabled' => false]);
        $b = $this->registry(['default_enabled' => false]);

        $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => [$a->key => true, $b->key => false],
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);

        $this->assertDatabaseHas('feature_flags', ['feature' => $a->key, 'enabled' => true]);
        $this->assertDatabaseHas('feature_flags', ['feature' => $b->key, 'enabled' => false]);
    }

    public function test_update_returns_the_full_resulting_flag_map(): void
    {
        $superAdmin = $this->user('super_admin');
        $feature = $this->registry(['default_enabled' => false]);

        $response = $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => [$feature->key => true],
            ])
            ->assertOk();

        $this->assertTrue($response->json("flags.{$feature->key}"));
    }

    public function test_update_rejects_enabling_a_feature_whose_dependency_is_off(): void
    {
        $superAdmin = $this->user('super_admin');
        $parent = $this->registry(['default_enabled' => false]);
        $child = $this->registry(['dependencies' => [$parent->key], 'default_enabled' => false]);

        // parent stays off, child goes on — dependency violation
        $response = $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => [$parent->key => false, $child->key => true],
            ])
            ->assertStatus(400)
            ->assertJsonFragment(['success' => false]);

        $this->assertArrayHasKey($child->key, $response->json('fieldErrors'));
        $this->assertStringContainsString($parent->key, $response->json("fieldErrors.{$child->key}"));
    }

    public function test_update_allows_enabling_a_feature_when_its_dependency_is_also_enabled(): void
    {
        $superAdmin = $this->user('super_admin');
        $parent = $this->registry(['default_enabled' => false]);
        $child = $this->registry(['dependencies' => [$parent->key], 'default_enabled' => false]);

        $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => [$parent->key => true, $child->key => true],
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);
    }

    public function test_update_ignores_keys_not_in_registry(): void
    {
        $superAdmin = $this->user('super_admin');

        // Should succeed — unknown keys are silently skipped, not a validation error.
        $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => ['completely_unknown_key_xyz' => true],
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);
    }

    public function test_update_requires_flags_field(): void
    {
        $superAdmin = $this->user('super_admin');

        $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [])
            ->assertStatus(400)
            ->assertJsonFragment(['success' => false]);
    }

    public function test_update_records_updated_by_on_the_flag_row(): void
    {
        $superAdmin = $this->user('super_admin');
        $feature = $this->registry(['default_enabled' => false]);

        $this->actingAs($superAdmin, 'api')
            ->postJson('/api/v1/portal-settings/features', [
                'flags' => [$feature->key => true],
            ])
            ->assertOk();

        $flag = FeatureFlag::query()->where('feature', $feature->key)->first();
        $this->assertNotNull($flag);
        $this->assertSame($superAdmin->id, $flag->updated_by);
    }
}
