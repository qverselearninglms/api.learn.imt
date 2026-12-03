<?php

namespace Tests\Feature\Progression;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Progression\PromotionRun;
use App\Models\User;
use App\Modules\Progression\Exceptions\ProgressionException;
use App\Modules\Progression\Services\PromotionRunService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * B30 item 12 follow-up (found live 2026-10-03) — commit() unconditionally
 * dereferenced $run->targetSession->name, which null-pointer-crashes the
 * moment target_session_id is null (a SESSION-structured major program's
 * genuinely final run, which B30 item 12 made legal to create). Fixed to
 * fall back to confirming the SOURCE session's name instead.
 */
class PromotionRunNullTargetCommitTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $u = 'npc' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'NullCommit', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        return $user->fresh();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Migration 2026_09_30_000001 (which made this column nullable)
        // is still pending in this environment — same deploy blocker as
        // everything else from this session (the harness won't let
        // artisan migrate run here). Skip gracefully rather than fail on
        // an unrelated NOT NULL violation; this test is ready to run the
        // moment that migration lands.
        $column = collect(\Illuminate\Support\Facades\Schema::getColumns('promotion_runs'))->firstWhere('name', 'target_session_id');
        if ($column === null || $column['nullable'] !== true) {
            $this->markTestSkipped('promotion_runs.target_session_id is still NOT NULL — migration 2026_09_30_000001 has not run in this environment yet.');
        }
    }

    private function sessionOnlyRun(): array
    {
        $admin = $this->admin();
        // Note: commit()'s null-target handling only cares about
        // target_session_id being null on the row itself — not whether
        // the major program is actually SESSION-structured — so
        // term_structure is left at its default here (that column's own
        // migration, 2026_09_29_000001, hasn't run against this DB yet
        // either, same blocker as the payment-routing migrations).
        $mp = MajorProgram::query()->create(['code' => 'NPC' . uniqid(), 'name' => 'Null Commit Program', 'is_active' => true]);
        $source = AcademicSession::query()->create(['major_program_id' => $mp->id, 'name' => 'S' . random_int(10000, 99999), 'start_date' => now()->subYear(), 'end_date' => now(), 'is_active' => true]);

        $run = PromotionRun::query()->create([
            'major_program_id' => $mp->id,
            'source_session_id' => $source->id,
            'target_session_id' => null,
            'status' => 'PREVIEW_READY',
            'created_by' => $admin->id,
        ]);

        return [$admin, $source, $run];
    }

    public function test_committing_a_null_target_run_confirms_against_the_source_session_name_without_crashing(): void
    {
        [$admin, $source, $run] = $this->sessionOnlyRun();
        $service = app(PromotionRunService::class);

        $committed = $service->commit($run, $source->name, $admin);

        $this->assertSame('COMMITTING', $committed->status);
    }

    public function test_a_wrong_confirmation_text_on_a_null_target_run_throws_a_mismatch_not_a_crash(): void
    {
        [$admin, , $run] = $this->sessionOnlyRun();
        $service = app(PromotionRunService::class);

        $this->expectException(ProgressionException::class);
        $service->commit($run, 'definitely the wrong name', $admin);
    }
}
