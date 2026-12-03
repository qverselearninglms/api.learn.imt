<?php

namespace Tests\Feature\User;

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
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-03: a withdrawn, suspended, rusticated or deferred student is
 * brought back on an approval, into a session at a level; the register keeps
 * it, and a mistaken entry can be reversed.
 */
class ReadmissionTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $sa;

    private Program $program;

    private AcademicSession $y1;

    private AcademicSession $y2;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'rd'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa$u", 'super_admin');
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->y1 = AcademicSession::query()->create(['name' => '1991/1992', 'start_date' => '1991-10-01', 'end_date' => '1992-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->y2 = AcademicSession::query()->create(['name' => '1992/1993', 'start_date' => '1992-10-01', 'end_date' => '1993-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        Semester::query()->create(['academic_session_id' => $this->y2->id, 'name' => 'First', 'start_date' => '1992-10-01', 'end_date' => '1993-02-28']);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('Q'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        foreach ([100, 200, 300, 400] as $n) {
            Level::query()->firstOrCreate(['numeric_value' => $n], ['name' => "$n Level"]);
        }

        $user = $this->user("st$u", 'student');
        $this->student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "MAT$u", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE',
            'admission_date' => '1991-10-01', 'status' => 'WITHDRAWN', 'current_level_id' => $this->level(100), 'entry_level_id' => $this->level(100)]);
        // They finished 1991/1992 at 100 level and were promoted, then withdrew.
        StudentSessionStanding::query()->create(['student_id' => $this->student->id, 'academic_session_id' => $this->y1->id, 'program_id' => $this->program->id,
            'level_id' => $this->level(100), 'next_level_id' => $this->level(200), 'registration_status' => 'REGISTERED', 'outcome' => 'PROMOTED', 'state' => 'FINALIZED']);
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function level(int $n): int
    {
        return (int) Level::query()->where('numeric_value', $n)->value('id');
    }

    private function readmit(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/{$this->student->id}/readmission", $over + [
            'resumeSessionId' => $this->y2->id, 'levelNumber' => 200, 'approvalAuthority' => 'SENATE',
            'approvalReference' => 'SEN/92/14', 'approvalDate' => '1992-09-01', 'reason' => 'Readmitted on appeal after withdrawal.',
        ]);
    }

    public function test_a_withdrawn_student_is_listed_and_offered_the_next_level(): void
    {
        $deleted = $this->user("del{$this->u}", 'student');
        $deleted->forceFill(['deleted_at' => now()])->save();
        Student::query()->create(['user_id' => $deleted->id, 'matric_number' => "DEL{$this->u}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE', 'admission_date' => '1991-10-01', 'status' => 'WITHDRAWN']);

        $rows = collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/users/students/readmission?majorProgramId='.$this->program->major_program_id)->assertOk()->json('data'));
        $this->assertSame([$this->student->id], $rows->pluck('studentId')->all(), 'the deleted account is left out');
        $this->assertSame('READMISSION', $rows[0]['kind']);
        $this->assertSame(200, $rows[0]['suggestedLevel']['levelNumber'], 'promoted before withdrawing: continues at 200');

        $opt = $this->actingAs($this->sa, 'api')->getJson("/api/v1/users/students/{$this->student->id}/readmission")->assertOk()->json('data');
        $this->assertSame([100, 200, 300, 400], array_column($opt['levels'], 'levelNumber'));
        $sessions = collect($opt['sessions'])->keyBy('id');
        $this->assertFalse($sessions[$this->y1->id]['available'], 'its result is final');
        $this->assertTrue($sessions[$this->y2->id]['available']);
    }

    public function test_readmission_makes_the_student_active_at_the_level_in_the_session(): void
    {
        $this->readmit()->assertCreated()->assertJsonPath('data.kind', 'READMISSION')->assertJsonPath('data.resumeLevel.levelNumber', 200)
            ->assertJsonPath('data.approvalReference', 'SEN/92/14');

        $s = $this->student->fresh();
        $this->assertSame('ACTIVE', $s->status);
        $this->assertSame($this->level(200), (int) $s->current_level_id);
        $standing = StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->y2->id)->first();
        $this->assertNotNull($standing);
        $this->assertSame(['OPEN', 'NOT_REGISTERED', $this->level(200)], [$standing->state, $standing->registration_status, (int) $standing->level_id]);
        $this->assertTrue(DB::table('audit_logs')->where('entity_type', 'Student')->where('entity_id', $s->id)->where('action', 'READMIT')->exists());

        $register = $this->actingAs($this->sa, 'api')->getJson('/api/v1/users/students/readmission/register?search=MAT'.$this->u)->assertOk()->json('data');
        $this->assertSame('SEN/92/14', $register[0]['approvalReference']);

        // Now active: not offered again.
        $this->readmit()->assertStatus(422)->assertJsonPath('code', 'NOT_INACTIVE');
    }

    public function test_the_approval_and_an_offered_level_are_required(): void
    {
        $this->readmit(['approvalReference' => ''])->assertStatus(422);
        $this->readmit(['approvalAuthority' => 'FRIEND'])->assertStatus(422);
        $this->readmit(['levelNumber' => 900])->assertStatus(422)->assertJsonPath('code', 'LEVEL_NOT_ALLOWED');
        $this->readmit(['resumeSessionId' => $this->y1->id])->assertStatus(422)->assertJsonPath('code', 'SESSION_FINALIZED');
        $this->assertSame('WITHDRAWN', $this->student->fresh()->status);
    }

    public function test_a_mistaken_readmission_is_reversed_unless_courses_were_registered(): void
    {
        $id = $this->readmit()->assertCreated()->json('data.id');

        $course = Course::query()->create(['code' => "C{$this->u}", 'title' => 'C', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level(200)]);
        $sem = Semester::query()->where('academic_session_id', $this->y2->id)->first();
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->y2->id, 'semester_id' => $sem->id, 'status' => 'OPEN']);
        $enrollment = DB::table('student_enrollments')->insertGetId(['student_id' => $this->student->id, 'offering_id' => $offering->id, 'semester_id' => $sem->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/readmissions/$id/reverse", ['reason' => 'Entered for the wrong student'])
            ->assertStatus(422)->assertJsonPath('code', 'HAS_REGISTRATIONS');

        DB::table('student_enrollments')->where('id', $enrollment)->update(['status' => 'DROPPED']);
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/readmissions/$id/reverse", ['reason' => 'Entered for the wrong student'])
            ->assertOk()->assertJsonPath('data.reversalReason', 'Entered for the wrong student');

        $s = $this->student->fresh();
        $this->assertSame(['WITHDRAWN', $this->level(100)], [$s->status, (int) $s->current_level_id]);
        $this->assertFalse(StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->y2->id)->exists(), 'the standing it created is removed');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/readmissions/$id/reverse", ['reason' => 'again please'])
            ->assertStatus(422)->assertJsonPath('code', 'ALREADY_REVERSED');
    }

    public function test_a_suspended_student_with_a_disabled_login_is_reinstated_and_can_log_in(): void
    {
        $this->student->update(['status' => 'SUSPENDED']);
        DB::table('users')->where('id', $this->student->user_id)->update(['is_active' => false]);

        $this->readmit(['approvalAuthority' => 'VICE_CHANCELLOR'])->assertCreated()->assertJsonPath('data.kind', 'REINSTATEMENT');
        $this->assertTrue((bool) DB::table('users')->where('id', $this->student->user_id)->value('is_active'));
    }

    public function test_students_cannot_use_it(): void
    {
        $this->actingAs($this->student->user, 'api')->getJson('/api/v1/users/students/readmission')->assertForbidden();
        $this->actingAs($this->student->user, 'api')->postJson("/api/v1/users/students/{$this->student->id}/readmission", [
            'resumeSessionId' => $this->y2->id, 'levelNumber' => 200, 'approvalAuthority' => 'SENATE',
            'approvalReference' => 'X/1', 'approvalDate' => '1992-09-01', 'reason' => 'Let me back in please',
        ])->assertForbidden();
        $this->assertSame('WITHDRAWN', $this->student->fresh()->status);
    }
}
