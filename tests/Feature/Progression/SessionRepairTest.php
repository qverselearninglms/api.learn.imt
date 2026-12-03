<?php

namespace Tests\Feature\Progression;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Progression\Services\SessionRepairService;
use App\Modules\Progression\Services\SourceStandingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-28: the next session was switched on without moving students on,
 * and "Move on" moved nobody (no record in the session they were leaving).
 * The repair moves them one level up, drops their new-session registrations
 * of last session's level (Moodle untouched), and leaves new entrants alone.
 */
class SessionRepairTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Program $program;

    private AcademicSession $old;

    private AcademicSession $new;

    private Semester $oldFirst;

    private Semester $newFirst;

    private Level $l100;

    private Level $l200;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'sr'.substr(md5(uniqid('', true)), 0, 6);
        $this->l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->l200 = Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->old = AcademicSession::query()->create(['name' => substr("O$u", 0, 20), 'start_date' => now()->subMonths(11), 'end_date' => now()->addMonths(1), 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->new = AcademicSession::query()->create(['name' => substr("N$u", 0, 20), 'start_date' => now()->subDays(5), 'end_date' => now()->addMonths(12), 'is_active' => true, 'major_program_id' => $mp->id]);
        $this->oldFirst = Semester::query()->create(['academic_session_id' => $this->old->id, 'name' => 'First', 'start_date' => now()->subMonths(11), 'end_date' => now()->subMonths(6)]);
        $this->newFirst = Semester::query()->create(['academic_session_id' => $this->new->id, 'name' => 'First', 'start_date' => now()->subDays(5), 'end_date' => now()->addMonths(5)]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco $u", 'code' => substr("E$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
    }

    private function student(Level $level, AcademicSession $admittedInto): Student
    {
        $this->n++;
        $user = User::query()->create(['email' => "{$this->u}{$this->n}@test.local", 'username' => "{$this->u}{$this->n}", 'first_name' => 'S', 'last_name' => "N{$this->n}", 'password_hash' => bcrypt('x')]);

        return Student::query()->create(['user_id' => $user->id, 'matric_number' => "M{$this->u}{$this->n}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME',
            'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $level->id, 'entry_session_id' => $admittedInto->id]);
    }

    private function enrol(Student $s, CourseOffering $o): StudentEnrollment
    {
        return StudentEnrollment::query()->create(['student_id' => $s->id, 'offering_id' => $o->id, 'semester_id' => $o->semester_id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
    }

    public function test_students_left_behind_are_moved_up_and_last_sessions_courses_dropped_from_the_new_one(): void
    {
        $eco101 = Course::query()->create(['code' => substr('ECO101'.$this->u, 0, 15), 'title' => 'Eco', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->l100->id, 'curriculum_semester' => 1]);
        $oldOffering = CourseOffering::query()->create(['course_id' => $eco101->id, 'academic_session_id' => $this->old->id, 'semester_id' => $this->oldFirst->id, 'status' => 'OPEN']);
        $newOffering = CourseOffering::query()->create(['course_id' => $eco101->id, 'academic_session_id' => $this->new->id, 'semester_id' => $this->newFirst->id, 'status' => 'OPEN']);

        $left = $this->student($this->l100, $this->old);
        $kept = $this->enrol($left, $oldOffering);
        $wrong = $this->enrol($left, $newOffering);
        $newcomer = $this->student($this->l100, $this->new);

        $repair = app(SessionRepairService::class);
        $preview = $repair->preview($this->old, $this->new, $this->program->major_program_id, null);
        $ids = array_column($preview['students'], 'studentId');
        $this->assertContains($left->id, $ids);
        $this->assertNotContains($newcomer->id, $ids, 'a new entrant is not moved on');
        $row = collect($preview['students'])->firstWhere('studentId', $left->id);
        $this->assertSame(['MOVE', 200], [$row['action'], $row['correctLevel']['number']]);
        $this->assertSame([$wrong->id], array_column($row['registrationsToDrop'], 'enrollmentId'));

        $admin = User::query()->create(['email' => "{$this->u}a@test.local", 'username' => "{$this->u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        $notReady = $repair->apply($this->old, $this->new, $this->program->major_program_id, null, $admin);
        $this->assertSame(0, $notReady['moved'], 'records not ready (no fees, no grades...): left pending');
        $r = $repair->apply($this->old, $this->new, $this->program->major_program_id, null, $admin, [$left->id]);
        $this->assertSame(1, $r['moved'], 'moved with an override');

        $this->assertSame($this->l200->id, (int) $left->fresh()->current_level_id);
        $this->assertSame($this->l100->id, (int) StudentSessionStanding::query()->where('student_id', $left->id)->where('academic_session_id', $this->old->id)->value('level_id'));
        $this->assertSame($this->l200->id, (int) StudentSessionStanding::query()->where('student_id', $left->id)->where('academic_session_id', $this->new->id)->value('level_id'));
        $this->assertNotSame('ENROLLED', $wrong->fresh()->status);
        $this->assertSame('ENROLLED', $kept->fresh()->status, 'last session registrations (being graded) are untouched');
        $this->assertSame($this->l100->id, (int) $newcomer->fresh()->current_level_id);

        $again = $repair->preview($this->old, $this->new, $this->program->major_program_id, null);
        $this->assertSame('OK', collect($again['students'])->firstWhere('studentId', $left->id)['action']);
    }

    public function test_a_level_changed_after_the_switch_is_judged_from_before_it(): void
    {
        $s = $this->student($this->l200, $this->old);
        $cutoff = now()->subDays(3);
        DB::table('audit_logs')->insert(['user_id' => $s->user_id, 'action' => 'UPDATE_PLACEMENT', 'entity_type' => 'Student', 'entity_id' => $s->id,
            'old_values' => json_encode(['levelNumber' => 100]), 'new_values' => json_encode(['levelNumber' => 200]), 'created_at' => now()->subDays(2)]);

        $row = collect(app(SessionRepairService::class)->preview($this->old, $this->new, $this->program->major_program_id, $cutoff)['students'])->firstWhere('studentId', $s->id);
        $this->assertTrue($row['levelChangedAfterCutoff']);
        $this->assertSame([100, 200], [$row['sourceLevel']['number'], $row['correctLevel']['number']], 'not moved to 300');
    }

    public function test_moving_on_records_students_who_had_no_record(): void
    {
        $s = $this->student($this->l100, $this->old);
        $newcomer = $this->student($this->l100, $this->new);
        $service = app(SourceStandingService::class);
        $this->assertSame(1, $service->countMissing($this->old, $this->new, $this->program->major_program_id));

        $service->create($this->old, $this->new, $this->program->major_program_id);
        $this->assertTrue(StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->old->id)->exists());
        $this->assertFalse(StudentSessionStanding::query()->where('student_id', $newcomer->id)->exists());
    }

    public function test_the_api_needs_the_target_name_to_apply(): void
    {
        $admin = User::query()->create(['email' => "{$this->u}sa@test.local", 'username' => "{$this->u}sa", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $q = ['sourceSessionId' => $this->old->id, 'targetSessionId' => $this->new->id];

        $this->actingAs($admin, 'api')->getJson('/api/v1/session-repair/preview?'.http_build_query($q))->assertOk()->assertJsonPath('data.target.id', $this->new->id);
        $this->actingAs($admin, 'api')->postJson('/api/v1/session-repair/apply', $q + ['confirmTargetSessionName' => 'wrong'])->assertUnprocessable();
    }
}
