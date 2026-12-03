<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-25, found live: after 2026/2027 and its First Semester were
 * activated, 2025/2026's Second Semester was still active, and deactivating
 * a session from the Sessions screen did nothing. Now one session and one
 * semester are active per major program: activating a session switches off
 * the others' semesters and starts it in its first semester, activating a
 * semester switches off every other one, and deactivating works.
 */
class OneActiveTermTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private AcademicSession $old;

    private AcademicSession $new;

    private Semester $oldSecond;

    private Semester $newFirst;

    private Semester $newSecond;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'oa'.substr(md5(uniqid('', true)), 0, 8);
        $this->admin = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        AcademicSession::query()->update(['is_active' => false]);
        Semester::query()->update(['is_active' => false]);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);

        // 2025/2026 has ended but is still marked active, in its second semester.
        $this->old = AcademicSession::query()->create(['name' => substr("O$u", 0, 20), 'start_date' => now()->subMonths(13), 'end_date' => now()->subDay(), 'is_active' => true, 'major_program_id' => $mp->id]);
        Semester::query()->create(['academic_session_id' => $this->old->id, 'name' => 'First', 'start_date' => now()->subMonths(13), 'end_date' => now()->subMonths(7), 'is_active' => false]);
        $this->oldSecond = Semester::query()->create(['academic_session_id' => $this->old->id, 'name' => 'Second', 'start_date' => now()->subMonths(6), 'end_date' => now()->subDay(), 'is_active' => true]);

        $this->new = AcademicSession::query()->create(['name' => substr("N$u", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => false, 'major_program_id' => $mp->id]);
        // Second created first: "first" means earliest start date.
        $this->newSecond = Semester::query()->create(['academic_session_id' => $this->new->id, 'name' => 'Second', 'start_date' => now()->addMonths(6), 'end_date' => now()->addYear(), 'is_active' => false]);
        $this->newFirst = Semester::query()->create(['academic_session_id' => $this->new->id, 'name' => 'First', 'start_date' => now(), 'end_date' => now()->addMonths(5), 'is_active' => false]);
    }

    private function active(): array
    {
        return Semester::query()->whereIn('academic_session_id', [$this->old->id, $this->new->id])->where('is_active', true)->pluck('id')->all();
    }

    public function test_activating_a_session_switches_off_the_old_semesters_and_starts_in_the_first_semester(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$this->new->id}/activate")->assertOk();

        $this->assertFalse($this->old->fresh()->is_active);
        $this->assertTrue($this->new->fresh()->is_active);
        $this->assertSame([$this->newFirst->id], $this->active(), "only the new session's first semester");
    }

    public function test_activating_a_semester_switches_off_every_other_one(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$this->new->id}/activate")->assertOk();
        // A stale active semester from the old session (as found live).
        $this->oldSecond->update(['is_active' => true]);

        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/semesters/{$this->newSecond->id}/activate")->assertOk();
        $this->assertSame([$this->newSecond->id], $this->active());
    }

    public function test_deactivating_from_the_sessions_screen_works_and_sessions_can_be_corrected(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$this->new->id}/activate")->assertOk();

        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$this->new->id}", ['isActive' => false])->assertOk()
            ->assertJsonPath('data.isActive', false);
        $this->assertFalse($this->new->fresh()->is_active);
        $this->assertSame([], $this->active(), 'its semesters go off with it');

        // A typo in the name and dates is corrected.
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/academic/sessions/{$this->new->id}", ['name' => '2026/2027', 'endDate' => now()->addYear()->addMonth()->toDateString()])
            ->assertOk()->assertJsonPath('data.name', '2026/2027');
    }

    public function test_the_repair_switches_off_semesters_of_inactive_sessions(): void
    {
        $this->old->update(['is_active' => false]); // as left behind live: session off, its semester on

        (require base_path('database/migrations/2026_11_25_000005_deactivate_semesters_of_inactive_sessions.php'))->up();

        $this->assertFalse($this->oldSecond->fresh()->is_active);
    }
}
