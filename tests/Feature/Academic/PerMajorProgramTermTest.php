<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Services\FeeGeneratorService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-10-29: with one active session per major program, everything that
 * needs "the current term" — calendar, session/semester endpoints, fees,
 * progression activation — uses the caller's own major program's, never the
 * first active session found.
 */
class PerMajorProgramTermTest extends TestCase
{
    use DatabaseTransactions;

    private User $studentUser;
    private AcademicSession $fullTimeSession;
    private AcademicSession $partTimeSession;
    private MajorProgram $fullTime;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'pt' . substr(md5(uniqid('', true)), 0, 8);

        AcademicSession::query()->update(['is_active' => false]);
        Semester::query()->update(['is_active' => false]);
        $this->fullTime = MajorProgram::query()->create(['code' => "F$u", 'name' => "Full-Time $u"]);
        $partTime = MajorProgram::query()->create(['code' => "P$u", 'name' => "Part-Time $u"]);
        // Full-Time's session first, so "the first active session" is the wrong one for a Part-Time student.
        $this->fullTimeSession = AcademicSession::query()->create(['name' => substr("F$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $this->fullTime->id]);
        $this->partTimeSession = AcademicSession::query()->create(['name' => substr("P$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $partTime->id]);
        foreach ([$this->fullTimeSession, $this->partTimeSession] as $session) {
            Semester::query()->create(['academic_session_id' => $session->id, 'name' => "First {$session->id}", 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(5), 'is_active' => true]);
        }

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $partTime->id, 'name' => "Acc $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);

        $this->studentUser = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'S', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        Student::query()->create(['user_id' => $this->studentUser->id, 'matric_number' => "M$u", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE']);
    }

    public function test_the_calendar_and_active_endpoints_answer_with_the_callers_own_major_programs_term(): void
    {
        $as = $this->actingAs($this->studentUser, 'api');

        $as->getJson('/api/v1/academic-calendar')->assertOk()->assertJsonPath('session.id', $this->partTimeSession->id);
        $as->getJson('/api/v1/academic-calendar/sessions/active')->assertJsonPath('data.id', $this->partTimeSession->id);
        $as->getJson('/api/v1/academic/sessions/active')->assertJsonPath('data.id', $this->partTimeSession->id);
        $as->getJson('/api/v1/academic-calendar/semesters/active')->assertOk();
        $this->assertSame($this->partTimeSession->id, Semester::query()->find($as->getJson('/api/v1/academic/semesters/active')->json('data.id'))?->academic_session_id);

        // Another major program on request.
        $as->getJson("/api/v1/academic/sessions/active?majorProgramId={$this->fullTime->id}")->assertJsonPath('data.id', $this->fullTimeSession->id);
    }

    public function test_session_scoped_fees_are_billed_from_the_users_own_session(): void
    {
        $ownFee = FeeType::query()->create(['name' => 'PT session fee ' . uniqid(), 'category' => 'OTHER', 'amount' => 100, 'is_active' => true, 'session_id' => $this->partTimeSession->id, 'student_type' => 'ALL']);
        $otherFee = FeeType::query()->create(['name' => 'FT session fee ' . uniqid(), 'category' => 'OTHER', 'amount' => 100, 'is_active' => true, 'session_id' => $this->fullTimeSession->id, 'student_type' => 'ALL']);

        app(FeeGeneratorService::class)->resolveForUser($this->studentUser);

        $billed = Invoice::query()->where('user_id', $this->studentUser->id)->pluck('fee_type_id')->all();
        $this->assertContains($ownFee->id, $billed);
        $this->assertNotContains($otherFee->id, $billed);
    }

    public function test_progression_activation_also_waits_for_the_running_session_to_finish(): void
    {
        $admin = User::query()->create(['email' => 'adm' . uniqid() . '@test.local', 'username' => 'adm' . uniqid(), 'first_name' => 'A', 'last_name' => 'B', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $next = AcademicSession::query()->create(['name' => 'next' . substr(uniqid(), -6), 'start_date' => now()->addYear()->addDay(), 'end_date' => now()->addYears(2), 'is_active' => false, 'major_program_id' => $this->fullTime->id]);
        Semester::query()->create(['academic_session_id' => $next->id, 'name' => 'First next', 'start_date' => now()->addYear()->addDay(), 'end_date' => now()->addYear()->addMonths(5)]);

        $this->actingAs($admin, 'api')->postJson("/api/v1/academic-sessions/{$next->id}/activate")->assertStatus(409);
        $this->assertTrue($this->fullTimeSession->fresh()->is_active);
        // The other major program's session is never touched.
        $this->assertTrue($this->partTimeSession->fresh()->is_active);
    }
}
