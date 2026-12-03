<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseGroup;
use App\Models\Course\ProgramCourse;
use App\Models\Progression\PromotionPolicy;
use App\Models\User;
use App\Modules\Admission\Services\EntryLevelResolver;
use App\Modules\Progression\Services\CarryoverService;
use App\Modules\User\Services\StudentCreationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Direct entry (2026-11-28): direct-entry students start at the programme's
 * direct entry level (200 by default), after an admin approved their
 * qualification; transfers at the level the admin picks. Below their entry
 * level they skip departmental courses but still take General Studies.
 */
class DirectEntryTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Program $program;

    private AcademicSession $session;

    private Level $l100;

    private Level $l200;

    private Level $l300;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'de'.substr(md5(uniqid('', true)), 0, 6);
        $this->l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->l200 = Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $this->l300 = Level::query()->firstOrCreate(['numeric_value' => 300], ['name' => '300 Level']);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(10), 'is_active' => true, 'major_program_id' => $mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco $u", 'code' => substr("E$u", 0, 20),
            'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120, 'direct_entry_level_id' => $this->l200->id]);
    }

    private function user(?string $role = null): User
    {
        $this->n++;
        $user = User::query()->create(['email' => "{$this->u}{$this->n}@test.local", 'username' => "{$this->u}{$this->n}", 'first_name' => 'F', 'last_name' => "L{$this->n}", 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user->fresh();
    }

    private function choice(string $mode): AdmissionProgramChoice
    {
        return AdmissionProgramChoice::query()->create(['user_id' => $this->user('applicant')->id, 'session_id' => $this->session->id,
            'program_id' => $this->program->id, 'entry_mode' => $mode, 'study_mode' => 'online']);
    }

    public function test_the_entry_level_follows_the_entry_mode_and_programme(): void
    {
        $levels = app(EntryLevelResolver::class);
        $this->assertSame($this->l100->id, $levels->forChoice($this->choice('UTME')));
        $this->assertSame($this->l200->id, $levels->forChoice($this->choice('DIRECT_ENTRY')));

        $this->program->update(['direct_entry_level_id' => $this->l300->id]);
        $this->assertSame($this->l300->id, $levels->forChoice($this->choice('DIRECT_ENTRY')), 'some programmes take direct entry into 300 level');

        $this->program->update(['program_category' => 'CERTIFICATE']);
        $this->assertNull($levels->forChoice($this->choice('UTME')), 'certificate programmes have no level');
    }

    public function test_an_admin_approves_direct_entry_and_the_student_starts_at_200_level(): void
    {
        $admin = $this->user('admin');
        $choice = $this->choice('DIRECT_ENTRY');

        $pending = $this->actingAs($admin, 'api')->getJson('/api/v1/admissions/entry-verifications?status=PENDING&search='.urlencode($choice->user->email))->assertOk()->json('data');
        $this->assertSame([$choice->id], array_column($pending, 'choiceId'));

        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$choice->id}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.entryLevel.id', $this->l200->id);

        $student = app(StudentCreationService::class)->createFromProgramChoice($choice->user_id, $choice->fresh());
        $this->assertSame([$this->l200->id, $this->l200->id], [(int) $student->current_level_id, (int) $student->entry_level_id]);
    }

    public function test_a_transfer_needs_a_level_and_changing_the_choice_clears_the_decision(): void
    {
        $admin = $this->user('admin');
        $choice = $this->choice('TRANSFER');

        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$choice->id}/approve", [])->assertUnprocessable();
        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$choice->id}/approve", ['levelId' => $this->l300->id])
            ->assertOk()->assertJsonPath('data.entryLevel.id', $this->l300->id);

        $choice->fresh()->update(['entry_mode' => 'DIRECT_ENTRY']);
        $this->assertNull($choice->fresh()->entry_verification_status, 'a new entry mode is checked again');
    }

    public function test_change_to_utme_and_reject(): void
    {
        $admin = $this->user('admin');
        $a = $this->choice('DIRECT_ENTRY');
        $b = $this->choice('DIRECT_ENTRY');

        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$a->id}/change-to-utme", ['note' => 'Only one A-level paper'])->assertOk();
        $this->assertSame('UTME', $a->fresh()->entry_mode);

        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$b->id}/reject", [])->assertUnprocessable();
        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/entry-verifications/{$b->id}/reject", ['note' => 'Result not verifiable'])
            ->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $this->actingAs($this->user('tutor'), 'api')->getJson('/api/v1/admissions/entry-verifications')->assertForbidden();
    }

    public function test_direct_entry_skips_lower_departmental_courses_but_not_general_studies(): void
    {
        $code = fn (string $c) => substr($c.substr($this->u, 2), 0, 15);
        $gst = CourseGroup::query()->create(['name' => 'General Studies', 'code' => "G{$this->u}", 'required_for_direct_entry' => true]);
        $eco101 = Course::query()->create(['code' => $code('ECO101'), 'title' => 'Eco', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->l100->id, 'curriculum_semester' => 1]);
        $gst101 = Course::query()->create(['code' => $code('GST101'), 'title' => 'Eng', 'credit_units' => 2, 'course_type' => 'GENERAL', 'level_id' => $this->l100->id, 'curriculum_semester' => 1, 'course_group_id' => $gst->id]);
        foreach ([$eco101, $gst101] as $c) {
            ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $c->id, 'is_required' => true, 'course_group_id' => $c->course_group_id]);
        }

        $choice = $this->choice('DIRECT_ENTRY');
        $choice->forceFill(['entry_verification_status' => 'APPROVED', 'entry_level_id' => $this->l200->id])->saveQuietly();
        $student = app(StudentCreationService::class)->createFromProgramChoice($choice->user_id, $choice->fresh());

        $policy = new PromotionPolicy(['elective_failure_mode' => 'NONE']);
        $outstanding = app(CarryoverService::class)->outstandingCourses($student->fresh()->load('currentLevel'), $policy)
            ->map(fn (array $r) => $r['course']->id)->all();
        $this->assertContains($gst101->id, $outstanding, '100-level General Studies is still due');
        $this->assertNotContains($eco101->id, $outstanding, '100-level departmental courses are exempt');
    }
}
