<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Admission\AdmissionCycle;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Production 2026-10-28: two active "2026/2027" sessions (major programs 1
 * and 2), none institution-wide. Choices were filed under "the first active
 * session" and the application form refused to submit with "No active
 * academic session found".
 */
class ApplicantSessionTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;
    private MajorProgram $majorA;
    private MajorProgram $majorB;
    private AcademicSession $sessionA;
    private AcademicSession $sessionB;
    private Program $programB;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'as' . substr(md5(uniqid('', true)), 0, 8);
        $this->user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);

        AcademicSession::query()->update(['is_active' => false]);
        $this->majorA = MajorProgram::query()->create(['code' => "A$u", 'name' => "Full-Time $u"]);
        $this->majorB = MajorProgram::query()->create(['code' => "B$u", 'name' => "Part-Time $u"]);
        // Same name, one per major program — exactly production's shape.
        $this->sessionA = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $this->majorA->id]);
        $this->sessionB = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $this->majorB->id]);

        $faculty = Faculty::query()->create(['name' => "Faculty $u", 'code' => substr("F$u", 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr("D$u", 0, 10)]);
        $this->programB = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->majorB->id, 'name' => "Accountancy $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);
    }

    public function test_choosing_a_program_files_it_under_its_own_major_programs_session(): void
    {
        $this->actingAs($this->user, 'api')->postJson('/api/v1/admission/program-choice', [
            'programId' => $this->programB->id, 'entryMode' => 'UTME', 'studyMode' => 'online',
        ])->assertOk()
            ->assertJsonPath('data.session_id', $this->sessionB->id)
            ->assertJsonPath('data.major_program_name', $this->majorB->name);

        $choice = AdmissionProgramChoice::query()->where('user_id', $this->user->id)->sole();
        $this->assertSame($this->sessionB->id, (int) $choice->session_id);
        // The applicant never picked a major program directly; that stays unset.
        $this->assertNull($choice->major_program_id);
    }

    public function test_a_choice_filed_under_another_major_programs_session_is_moved_not_duplicated(): void
    {
        // The production row: session A, no major program, a program under B.
        AdmissionProgramChoice::query()->create(['user_id' => $this->user->id, 'session_id' => $this->sessionA->id, 'program_id' => $this->programB->id, 'entry_mode' => 'UTME', 'study_mode' => 'online']);
        $this->actingAs($this->user, 'api')->getJson('/api/v1/admission/student')->assertJsonPath('data.session_id', $this->sessionB->id);

        $this->actingAs($this->user, 'api')->postJson('/api/v1/admission/major-program-choice', ['majorProgramId' => $this->majorB->id])->assertOk();

        $choice = AdmissionProgramChoice::query()->where('user_id', $this->user->id)->sole();
        $this->assertSame([$this->sessionB->id, $this->majorB->id, $this->programB->id], [(int) $choice->session_id, (int) $choice->major_program_id, (int) $choice->program_id]);
    }

    public function test_program_choice_can_use_an_open_admission_session_that_is_not_active(): void
    {
        $session = AcademicSession::query()->create([
            'name' => 'Open' . substr(uniqid(), -6),
            'start_date' => now()->addYear(),
            'end_date' => now()->addYears(2),
            'is_active' => false,
            'major_program_id' => $this->majorB->id,
        ]);
        AdmissionCycle::query()->create([
            'session_id' => $session->id,
            'status' => 'OPEN',
            'application_start_date' => now(),
            'application_end_date' => null,
        ]);

        $this->actingAs($this->user, 'api')->postJson('/api/v1/admission/program-choice', [
            'programId' => $this->programB->id,
            'entryMode' => 'UTME',
            'studyMode' => 'online',
            'startTerm' => $session->name,
            'academicSessionId' => $session->id,
        ])->assertOk()
            ->assertJsonPath('data.session_id', $session->id)
            ->assertJsonPath('data.start_term', $session->name);

        $this->assertSame($session->id, (int) AdmissionProgramChoice::query()
            ->where('user_id', $this->user->id)
            ->sole()
            ->session_id);
    }

    public function test_the_repair_migration_moves_misfiled_choices_and_their_progress_once(): void
    {
        $choice = AdmissionProgramChoice::query()->create(['user_id' => $this->user->id, 'session_id' => $this->sessionA->id, 'program_id' => $this->programB->id]);
        DB::table('admission_stage_progress')->insert(['user_id' => $this->user->id, 'session_id' => $this->sessionA->id, 'step_id' => \App\Models\Admission\AdmissionStepDefinition::query()->value('id'), 'stage_key' => 'welcome', 'status' => 'COMPLETED']);

        $migration = require database_path('migrations/2026_10_28_000001_move_program_choices_to_their_major_program_session.php');
        $migration->up();
        $migration->up();

        $this->assertSame($this->sessionB->id, (int) $choice->fresh()->session_id);
        $this->assertSame($this->sessionB->id, (int) DB::table('admission_stage_progress')->where('user_id', $this->user->id)->value('session_id'));
    }

    public function test_with_one_session_per_major_program_none_is_guessed_without_a_major_program(): void
    {
        $this->assertNull(AcademicSession::activeFor(null));
        $this->assertSame($this->sessionB->id, AcademicSession::activeFor($this->majorB->id)?->id);
    }
}
