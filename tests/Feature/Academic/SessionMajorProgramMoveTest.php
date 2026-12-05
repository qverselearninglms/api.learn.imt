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
 * 2026-12-05: an existing session can be moved to (or out of) a major
 * program by editing it — same rules as creating it there: name unique per
 * major program, no overlap, one active session per scope.
 */
class SessionMajorProgramMoveTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private MajorProgram $mp;

    private MajorProgram $other;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'sm'.substr(md5(uniqid('', true)), 0, 8);
        $this->admin = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        AcademicSession::query()->delete();
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->other = MajorProgram::query()->create(['code' => "O$u", 'name' => "Other $u"]);
    }

    private function makeSession(string $name, ?MajorProgram $major, bool $active, string $start = '2026-11-01', string $end = '2027-10-31'): AcademicSession
    {
        return AcademicSession::query()->create(['name' => $name, 'start_date' => $start, 'end_date' => $end, 'is_active' => $active, 'major_program_id' => $major?->id]);
    }

    private function move(AcademicSession $s, ?int $majorProgramId)
    {
        return $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$s->id}", ['majorProgramId' => $majorProgramId]);
    }

    public function test_an_institution_wide_active_session_moves_into_a_major_program(): void
    {
        $s = $this->makeSession('2026/2027', null, true);

        $this->move($s, $this->mp->id)->assertOk()->assertJsonPath('data.majorProgramId', $this->mp->id);

        $this->assertSame($this->mp->id, (int) $s->fresh()->major_program_id);
        $this->assertTrue((bool) $s->fresh()->is_active);
        $this->assertSame($s->id, AcademicSession::activeFor($this->mp->id)?->id);
    }

    public function test_it_moves_back_to_institution_wide(): void
    {
        $s = $this->makeSession('2026/2027', $this->mp, false);

        $this->move($s, null)->assertOk()->assertJsonPath('data.majorProgramId', null);
    }

    public function test_the_name_must_be_free_in_the_target_major_program(): void
    {
        $this->makeSession('2026/2027', $this->mp, false, '2024-01-01', '2024-12-31');
        $s = $this->makeSession('2026/2027', $this->other, false);

        $this->move($s, $this->mp->id)->assertUnprocessable();
        $this->assertSame($this->other->id, (int) $s->fresh()->major_program_id);
    }

    public function test_an_active_session_cannot_join_a_major_program_already_running_one(): void
    {
        $this->makeSession('2025/2026', $this->mp, true, '2025-11-01', '2026-10-31');
        $s = $this->makeSession('2026/2027', $this->other, true);

        $this->move($s, $this->mp->id)->assertStatus(409);
        $this->assertSame($this->other->id, (int) $s->fresh()->major_program_id);
    }

    public function test_dates_must_not_overlap_a_session_of_the_target_major_program(): void
    {
        $this->makeSession('2026/2027', $this->mp, false);
        $s = $this->makeSession('2026/27B', $this->other, false, '2027-01-01', '2027-06-30');

        $this->move($s, $this->mp->id)->assertUnprocessable();
    }
}
