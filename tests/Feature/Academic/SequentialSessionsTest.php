<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-10-29: at most one active session per major program, and a session
 * must finish before that major program's next one starts. Two major
 * programs may each run their own session at the same time.
 */
class SequentialSessionsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private MajorProgram $fullTime;
    private MajorProgram $partTime;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'ss' . substr(md5(uniqid('', true)), 0, 8);
        $this->admin = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        AcademicSession::query()->delete();
        $this->fullTime = MajorProgram::query()->create(['code' => "F$u", 'name' => "Full-Time $u"]);
        $this->partTime = MajorProgram::query()->create(['code' => "P$u", 'name' => "Part-Time $u"]);
    }

    private function create(string $name, string $start, string $end, ?MajorProgram $major, bool $active = false): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin, 'api')->postJson('/api/v1/academic/sessions', [
            'name' => $name, 'startDate' => $start, 'endDate' => $end, 'isActive' => $active, 'majorProgramId' => $major?->id,
        ]);
    }

    public function test_two_major_programs_can_each_run_their_own_session_at_once(): void
    {
        $start = now()->subMonth()->toDateString();
        $end = now()->addYear()->toDateString();

        $this->create('2026/2027', $start, $end, $this->fullTime, true)->assertCreated();
        $this->create('2026/2027', $start, $end, $this->partTime, true)->assertCreated();

        $this->assertSame(2, AcademicSession::query()->where('is_active', true)->count());
    }

    public function test_a_major_programs_sessions_cannot_overlap_and_institution_wide_ones_overlap_nothing(): void
    {
        $this->create('2026/2027', '2026-09-01', '2027-07-31', $this->fullTime)->assertCreated();

        $this->create('2027/2028', '2027-07-01', '2028-07-31', $this->fullTime)
            ->assertStatus(422)->assertJsonFragment(['message' => 'SESSION_OVERLAP: these dates overlap 2026/2027 (2026-09-01 to 2027-07-31). A session must finish before the next one starts.']);
        $this->create('2027/2028', '2027-08-01', '2028-07-31', $this->fullTime)->assertCreated();

        // Another major program is unaffected; an institution-wide session clashes with every program.
        $this->create('2026/2027', '2026-09-01', '2027-07-31', $this->partTime)->assertCreated();
        $this->create('2026/27 all', '2027-01-01', '2027-06-30', null)->assertStatus(422);

        // Editing dates is checked too.
        $next = AcademicSession::query()->where('name', '2027/2028')->firstOrFail();
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$next->id}", ['startDate' => '2027-06-01'])->assertStatus(422);
    }

    public function test_the_next_session_waits_for_the_running_one_to_finish(): void
    {
        $current = AcademicSession::query()->create(['name' => '2026/2027', 'start_date' => now()->subMonths(10), 'end_date' => now()->addMonth(), 'is_active' => true, 'major_program_id' => $this->fullTime->id]);
        $next = AcademicSession::query()->create(['name' => '2027/2028', 'start_date' => now()->addMonth()->addDay(), 'end_date' => now()->addYear(), 'is_active' => false, 'major_program_id' => $this->fullTime->id]);

        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$next->id}/activate")
            ->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'SESSION_STILL_RUNNING: 2026/2027 is still active'));
        $this->assertTrue($current->fresh()->is_active);

        // End the running session, then the next one can start.
        $current->update(['end_date' => now()->subDay()]);
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$next->id}/activate")->assertOk();
        $this->assertFalse($current->fresh()->is_active);
        $this->assertTrue($next->fresh()->is_active);

        // A session that has already ended can't be brought back.
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$current->id}/activate")->assertStatus(422);
    }
}
