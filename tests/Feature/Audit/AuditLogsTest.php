<?php

namespace Tests\Feature\Audit;

use App\Models\Audit\AuditLog;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A48 (2026-09-25, found live) — two real bugs: GET /audit/logs/stats
 * was documented but 404'd because the route actually lived at the
 * top-level GET /audit/stats; and GET /audit/logs?entityType= matched
 * zero rows whenever a comma-separated list was sent (the audit
 * viewer's own "category" filter), since it compared the whole string
 * for exact equality.
 */
class AuditLogsTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $u = 'aud' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Audit', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_stats_is_reachable_at_the_documented_logs_prefixed_path(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'api')->getJson('/api/v1/audit/logs/stats')->assertOk();
    }

    public function test_entity_type_accepts_a_comma_separated_list(): void
    {
        $admin = $this->admin();

        $typeA = 'TestEntityA' . uniqid();
        $typeB = 'TestEntityB' . uniqid();
        AuditLog::query()->create(['user_id' => $admin->id, 'action' => 'CREATE', 'entity_type' => $typeA, 'entity_id' => 1, 'created_at' => now()]);
        AuditLog::query()->create(['user_id' => $admin->id, 'action' => 'CREATE', 'entity_type' => $typeB, 'entity_id' => 2, 'created_at' => now()]);

        $response = $this->actingAs($admin, 'api')->getJson('/api/v1/audit/logs?entityType=' . urlencode("{$typeA},{$typeB}") . '&limit=100')->assertOk();

        $entityTypes = collect($response->json('data'))->pluck('entityType')->all();
        $this->assertContains($typeA, $entityTypes);
        $this->assertContains($typeB, $entityTypes);
    }
}
