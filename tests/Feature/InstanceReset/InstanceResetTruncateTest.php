<?php

namespace Tests\Feature\InstanceReset;

use App\Modules\InstanceReset\Jobs\InstanceResetJob;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Instance reset empties a table with TRUNCATE (2026-11-19): ids start
 * again at 1. A table that surviving rows still point at is emptied row by
 * row instead, never truncated.
 */
class InstanceResetTruncateTest extends TestCase
{
    private function empty(string $table): int
    {
        $job = (new \ReflectionClass(InstanceResetJob::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod($job, 'deleteTable');

        return $m->invoke($job, $table);
    }

    public function test_a_table_nothing_points_at_is_truncated_and_ids_restart(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('TRUNCATE path is MySQL only.');
        }
        $row = ['action' => 'x', 'method' => 'GET', 'path' => 'api/v1/x', 'status' => 500, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('user_problem_events')->insert([$row, $row]);

        $this->assertSame(2, $this->empty('user_problem_events'));
        $this->assertSame(0, DB::table('user_problem_events')->count());
        $this->assertSame(1, DB::table('user_problem_events')->insertGetId($row), 'ids start again at 1');
        DB::table('user_problem_events')->truncate();
    }

    public function test_a_table_still_referenced_is_not_truncated(): void
    {
        $job = (new \ReflectionClass(InstanceResetJob::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod($job, 'canTruncate');
        // Roles are referenced by user_roles, which always has the seeded super admin.
        if (DB::table('user_roles')->exists()) {
            $this->assertFalse($m->invoke($job, 'roles'));
        } else {
            $this->markTestSkipped('No user_roles rows to reference roles.');
        }
    }
}
