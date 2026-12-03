<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AcademicSessionDeletionContractTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = substr(md5(uniqid('', true)), 0, 8);
        $this->admin = User::query()->create([
            'email' => "$tag@test.local",
            'username' => $tag,
            'first_name' => 'Admin',
            'last_name' => $tag,
            'password_hash' => bcrypt('x'),
        ]);
        UserRole::query()->create([
            'user_id' => $this->admin->id,
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
        ]);
    }

    public function test_preview_returns_semesters_and_scope_compatible_targets(): void
    {
        $source = $this->makeSession('Source');
        $target = $this->makeSession('Target');
        $semester = Semester::query()->create([
            'academic_session_id' => $source->id,
            'name' => 'First Semester',
            'start_date' => now(),
            'end_date' => now()->addMonths(5),
        ]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson("/api/v1/academic-sessions/{$source->id}/delete-preview")
            ->assertOk()
            ->assertJsonPath('data.session.id', $source->id)
            ->assertJsonPath('data.semester_count', 1)
            ->assertJsonPath('data.semesters.0.id', $semester->id);

        $this->assertContains($target->id, array_column(
            $response->json('data.reassign_targets'),
            'id'
        ));
    }

    public function test_active_session_requires_explicit_force_confirmation(): void
    {
        $session = $this->makeSession('Active', true);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/academic-sessions/{$session->id}/delete", [
                'mode' => 'delete_semesters',
                'force' => false,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error', 'SESSION_LOCKED');

        $this->assertDatabaseHas('academic_sessions', ['id' => $session->id]);
    }

    public function test_reassignment_requires_a_target_session(): void
    {
        $session = $this->makeSession('NeedsTarget');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/academic-sessions/{$session->id}/delete", [
                'mode' => 'reassign_semesters',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'TARGET_SESSION_REQUIRED');
    }

    public function test_delete_mode_removes_the_session_and_its_semesters(): void
    {
        $session = $this->makeSession('Delete');
        $semester = Semester::query()->create([
            'academic_session_id' => $session->id,
            'name' => 'First Semester',
            'start_date' => now(),
            'end_date' => now()->addMonths(5),
        ]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/academic-sessions/{$session->id}/delete", [
                'mode' => 'delete_semesters',
                'target_session_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.mode', 'delete_semesters')
            ->assertJsonPath('data.deleted_semester_ids.0', $semester->id);

        $this->assertDatabaseMissing('academic_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('semesters', ['id' => $semester->id]);
    }

    public function test_reassignment_moves_semesters_before_removing_the_source_session(): void
    {
        $source = $this->makeSession('ReassignSource');
        $target = $this->makeSession('ReassignTarget');
        $semester = Semester::query()->create([
            'academic_session_id' => $source->id,
            'name' => 'First Semester',
            'start_date' => now(),
            'end_date' => now()->addMonths(5),
        ]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/v1/academic-sessions/{$source->id}/delete", [
                'mode' => 'reassign_semesters',
                'target_session_id' => $target->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.target_session_id', $target->id)
            ->assertJsonPath('data.reassigned_semester_ids.0', $semester->id);

        $this->assertDatabaseMissing('academic_sessions', ['id' => $source->id]);
        $this->assertDatabaseHas('semesters', [
            'id' => $semester->id,
            'academic_session_id' => $target->id,
        ]);
    }

    private function makeSession(string $label, bool $active = false): AcademicSession
    {
        return AcademicSession::query()->create([
            'name' => $label . substr(uniqid(), -6),
            'start_date' => now(),
            'end_date' => now()->addYear(),
            'is_active' => $active,
        ]);
    }
}
