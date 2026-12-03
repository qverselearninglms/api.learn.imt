<?php

namespace Tests\Feature\Configuration;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Configuration\FeatureFlag;
use App\Models\Configuration\FeatureRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FeatureRegistryTest extends TestCase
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
        $key = 'test_feat_'.substr(md5(uniqid('', true)), 0, 8);

        return FeatureRegistry::query()->create(array_merge([
            'key' => $key,
            'label' => 'Test Feature',
            'category' => 'test',
            'dependencies' => [],
            'default_enabled' => false,
        ], $attrs));
    }

    // ── GET /portal-settings/registry ────────────────────────────────────────

    public function test_index_requires_authentication(): void
    {
        $this->getJson('/api/v1/portal-settings/registry')->assertUnauthorized();
    }

    public function test_index_requires_admin_role(): void
    {
        $student = $this->user('student');

        $this->actingAs($student, 'api')
            ->getJson('/api/v1/portal-settings/registry')
            ->assertForbidden();
    }

    public function test_index_returns_active_registry_items(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry(['label' => 'Visible Feature', 'default_enabled' => true]);

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/registry')
            ->assertOk()
            ->assertJsonStructure(['registry']);

        $keys = collect($response->json('registry'))->pluck('key')->all();
        $this->assertContains($feature->key, $keys);
    }

    public function test_index_excludes_soft_deleted_items(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();
        $feature->delete();

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/registry')
            ->assertOk();

        $keys = collect($response->json('registry'))->pluck('key')->all();
        $this->assertNotContains($feature->key, $keys);
    }

    public function test_index_item_shape_matches_contract(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry(['category' => 'academics', 'dependencies' => [], 'default_enabled' => true]);

        $response = $this->actingAs($admin, 'api')
            ->getJson('/api/v1/portal-settings/registry')
            ->assertOk();

        $item = collect($response->json('registry'))->firstWhere('key', $feature->key);
        $this->assertNotNull($item);
        $this->assertSame($feature->key, $item['key']);
        $this->assertSame('Test Feature', $item['label']);
        $this->assertSame('academics', $item['category']);
        $this->assertSame([], $item['dependencies']);
        $this->assertTrue($item['defaultEnabled']);
    }

    // ── POST /portal-settings/registry ───────────────────────────────────────

    public function test_store_requires_admin_role(): void
    {
        $student = $this->user('student');

        $this->actingAs($student, 'api')
            ->postJson('/api/v1/portal-settings/registry', [
                'key' => 'new_feat', 'label' => 'New Feature',
            ])
            ->assertForbidden();
    }

    public function test_store_creates_a_new_registry_entry_and_its_flag(): void
    {
        $admin = $this->user('admin');
        $key = 'new_'.substr(md5(uniqid('', true)), 0, 8);

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/registry', [
                'key' => $key,
                'label' => 'New Feature',
                'category' => 'core',
                'dependencies' => [],
                'defaultEnabled' => true,
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);

        $this->assertDatabaseHas('feature_registry', ['key' => $key, 'label' => 'New Feature']);
        $this->assertDatabaseHas('feature_flags', ['feature' => $key]);

        $item = $response->json('registry');
        $this->assertSame($key, $item['key']);
        $this->assertArrayHasKey('createdAt', $item);
        $this->assertArrayHasKey('updatedAt', $item);
    }

    public function test_store_rejects_a_dependency_not_in_registry(): void
    {
        $admin = $this->user('admin');

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/registry', [
                'key' => 'dep_test_'.uniqid(),
                'label' => 'Dependent Feature',
                'dependencies' => ['nonexistent_dep_xyz'],
            ])
            ->assertStatus(400)
            ->assertJsonFragment(['success' => false]);

        // The key itself contains a dot ("dependencies.0"), which a JSON path can't address.
        $this->assertSame("Dependency 'nonexistent_dep_xyz' does not exist in registry", $response->json('fieldErrors')['dependencies.0'] ?? null);
    }

    public function test_store_accepts_a_valid_existing_dependency(): void
    {
        $admin = $this->user('admin');
        $parent = $this->registry();

        $childKey = 'child_'.substr(md5(uniqid('', true)), 0, 8);
        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/registry', [
                'key' => $childKey,
                'label' => 'Child Feature',
                'dependencies' => [$parent->key],
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);

        $this->assertDatabaseHas('feature_registry', ['key' => $childKey]);
    }

    public function test_store_resurrects_a_soft_deleted_key(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();
        $feature->delete();
        $this->assertSoftDeleted('feature_registry', ['key' => $feature->key]);

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/registry', [
                'key' => $feature->key,
                'label' => 'Resurrected Feature',
            ])
            ->assertOk()
            ->assertJsonFragment(['success' => true]);

        $this->assertNull(FeatureRegistry::withTrashed()->where('key', $feature->key)->value('deleted_at'));
    }

    public function test_store_requires_key_and_label(): void
    {
        $admin = $this->user('admin');

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/portal-settings/registry', [])
            ->assertStatus(400)
            ->assertJsonFragment(['success' => false]);
    }

    // ── DELETE /portal-settings/registry/{key} ────────────────────────────────

    public function test_destroy_requires_admin_role(): void
    {
        $student = $this->user('student');
        $feature = $this->registry();

        $this->actingAs($student, 'api')
            ->deleteJson("/api/v1/portal-settings/registry/{$feature->key}")
            ->assertForbidden();
    }

    public function test_destroy_soft_deletes_the_feature(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();
        // A registered feature has its flag row (the store endpoint makes it); deleting the feature keeps it.
        FeatureFlag::query()->create(['feature' => $feature->key, 'enabled' => false]);

        $this->actingAs($admin, 'api')
            ->deleteJson("/api/v1/portal-settings/registry/{$feature->key}")
            ->assertOk()
            ->assertJsonFragment(['success' => true]);

        $this->assertSoftDeleted('feature_registry', ['key' => $feature->key]);
        $this->assertDatabaseHas('feature_flags', ['feature' => $feature->key]);
    }

    public function test_destroy_returns_404_for_a_missing_key(): void
    {
        $admin = $this->user('admin');

        $this->actingAs($admin, 'api')
            ->deleteJson('/api/v1/portal-settings/registry/definitely_not_a_real_key')
            ->assertNotFound()
            ->assertJsonFragment(['success' => false]);
    }

    public function test_destroy_returns_404_for_already_soft_deleted_key(): void
    {
        $admin = $this->user('admin');
        $feature = $this->registry();
        $feature->delete();

        $this->actingAs($admin, 'api')
            ->deleteJson("/api/v1/portal-settings/registry/{$feature->key}")
            ->assertNotFound();
    }
}
