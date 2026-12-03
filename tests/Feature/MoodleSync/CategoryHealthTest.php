<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-10-07 — GET /moodle-sync/categories/health was 404ing on the admin
 * Categories page, and a Moodle DB outage on courses/pull surfaced as a bare
 * "Server Error" 500.
 */
class CategoryHealthTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $u = 'hl' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Health', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_health_reports_moodle_links_and_category_counts_without_throwing(): void
    {
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('getSiteInfo')->andThrow(new \RuntimeException('Moodle is not configured')));
        $this->mock(MoodleDbReader::class, fn ($m) => $m->shouldReceive('testConnection')->andReturn(['connected' => true, 'moodleVersion' => '5.1.3', 'error' => null]));

        $resp = $this->actingAs($this->admin(), 'api')->getJson('/api/v1/moodle-sync/categories/health')->assertOk();

        $resp->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.moodleApi.reachable', false)
            ->assertJsonPath('data.moodleApi.error', 'Moodle is not configured')
            ->assertJsonPath('data.moodleDb.connected', true)
            ->assertJsonStructure(['data' => ['checkedAt', 'categories' => ['total', 'synced', 'pending', 'failed', 'needsMapping', 'lastSyncAt']]]);
    }

    public function test_a_moodle_db_failure_during_pull_is_a_503_not_a_500(): void
    {
        $this->mock(MoodleDbReader::class, fn ($m) => $m->shouldReceive('table')->andThrow(
            new QueryException('moodle', 'select * from mdl_course', [], new \PDOException('SQLSTATE[HY000] [2002] Connection refused'))
        ));

        $this->actingAs($this->admin(), 'api')->postJson('/api/v1/moodle-sync/courses/pull')
            ->assertStatus(503)
            ->assertJsonPath('code', 'MOODLE_DB_UNAVAILABLE')
            ->assertJsonPath('error', 'SQLSTATE[HY000] [2002] Connection refused');
    }

    public function test_a_blank_moodle_db_driver_during_pull_is_a_503_not_a_500(): void
    {
        // Found live 2026-10-07: MOODLE_DB_CONNECTION blank in production .env → "Unsupported driver []."
        config(['database.connections.moodle.driver' => '']);
        app('db')->purge('moodle');

        $this->actingAs($this->admin(), 'api')->postJson('/api/v1/moodle-sync/courses/pull')
            ->assertStatus(503)
            ->assertJsonPath('code', 'MOODLE_DB_UNAVAILABLE');
    }
}
