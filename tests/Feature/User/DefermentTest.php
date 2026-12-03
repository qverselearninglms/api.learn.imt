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
 * 2026-12-03: a newly admitted student applies to defer their admission to a
 * later academic year with a reason; an admin approves or rejects it.
 */
class DefermentTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $sa;

    private Program $program;

    private AcademicSession $entry;

    private AcademicSession $next;

    private Student $student;

    private int $enrollmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'df'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa$u", 'super_admin');
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->entry = AcademicSession::query()->create(['name' => '2096/2097', 'start_date' => '2096-10-01', 'end_date' => '2097-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->next = AcademicSession::query()->create(['name' => '2097/2098', 'start_date' => '2097-10-01', 'end_date' => '2098-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        // 2098/2099 isn't created yet.
        $sem = Semester::query()->create(['academic_session_id' => $this->entry->id, 'name' => 'First', 'start_date' => '2096-10-01', 'end_date' => '2097-02-28']);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('Q'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);

        $user = $this->user("st$u", 'student');
        $this->student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "MAT$u", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE',
            'admission_date' => '2096-10-01', 'status' => 'ACTIVE', 'current_level_id' => $l100->id, 'entry_level_id' => $l100->id, 'entry_session_id' => $this->entry->id]);
        StudentSessionStanding::query()->create(['student_id' => $this->student->id, 'academic_session_id' => $this->entry->id, 'program_id' => $this->program->id,
            'level_id' => $l100->id, 'registration_status' => 'REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN']);
        $course = Course::query()->create(['code' => "C$u", 'title' => 'C', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $l100->id]);
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->entry->id, 'semester_id' => $sem->id, 'status' => 'OPEN']);
        $this->enrollmentId = (int) DB::table('student_enrollments')->insertGetId(['student_id' => $this->student->id, 'offering_id' => $offering->id, 'semester_id' => $sem->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function apply(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->student->user, 'api')->postJson('/api/v1/users/students/me/deferment', $over + [
            'targetYear' => '2097/2098', 'reasonCategory' => 'FINANCIAL', 'reason' => 'I cannot pay the fees this year and will be ready next year.',
        ]);
    }

    public function test_a_new_student_sees_the_years_applies_and_can_cancel(): void
    {
        $me = $this->actingAs($this->student->user, 'api')->getJson('/api/v1/users/students/me/deferment')->assertOk()->json('data');
        $this->assertTrue($me['eligible']);
        $this->assertSame([['year' => '2097/2098', 'sessionId' => $this->next->id, 'exists' => true], ['year' => '2098/2099', 'sessionId' => null, 'exists' => false]], $me['years']);

        $id = $this->apply()->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data.id');
        $this->apply()->assertStatus(422)->assertJsonPath('code', 'NOT_ELIGIBLE');

        $this->actingAs($this->user("ot{$this->u}", 'student'), 'api')->postJson("/api/v1/users/students/me/deferment/$id/cancel")->assertStatus(403);
        $this->actingAs($this->student->user, 'api')->postJson("/api/v1/users/students/me/deferment/$id/cancel")->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->apply(['targetYear' => '2098/2099'])->assertCreated()->assertJsonPath('data.targetSession', null);
    }

    public function test_only_offered_years_and_new_students(): void
    {
        $this->apply(['targetYear' => '2099/2100'])->assertStatus(422)->assertJsonPath('code', 'YEAR_NOT_ALLOWED');
        $this->apply(['reason' => 'short'])->assertStatus(422);

        StudentSessionStanding::query()->where('student_id', $this->student->id)->update(['state' => 'FINALIZED']);
        $this->actingAs($this->student->user, 'api')->getJson('/api/v1/users/students/me/deferment')->assertOk()->assertJsonPath('data.eligible', false);
        $this->apply()->assertStatus(422)->assertJsonPath('code', 'NOT_ELIGIBLE');
    }

    public function test_an_admin_approves_and_the_student_is_deferred_to_that_year(): void
    {
        $id = $this->apply()->json('data.id');
        $this->actingAs($this->student->user, 'api')->postJson("/api/v1/users/students/deferments/$id/approve")->assertForbidden();

        $row = collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/users/students/deferments?status=PENDING&search=MAT'.$this->u)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('FINANCIAL', $row['reasonCategory']);

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/deferments/$id/approve", ['note' => 'Approved by the Registrar'])
            ->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.droppedCourses', 1);

        $s = $this->student->fresh();
        $this->assertSame(['DEFERRED', $this->next->id], [$s->status, (int) $s->entry_session_id]);
        $this->assertNotSame('ENROLLED', DB::table('student_enrollments')->where('id', $this->enrollmentId)->value('status'));
        $this->assertSame('DEFERRED', StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->entry->id)->value('registration_status'));
        $this->assertTrue(DB::table('notifications')->where('user_id', $s->user_id)->where('subject', 'Deferment approved')->exists());

        // They resume on the readmission screen, in the year they deferred to.
        $this->actingAs($this->sa, 'api')->getJson("/api/v1/users/students/{$s->id}/readmission")->assertOk()
            ->assertJsonPath('data.kind', 'RESUMPTION')->assertJsonPath('data.deferredToYear', '2097/2098')->assertJsonPath('data.suggestedSessionId', $this->next->id);

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/deferments/$id/reject", ['note' => 'Too late now'])->assertStatus(422)->assertJsonPath('code', 'NOT_PENDING');
    }

    public function test_a_rejection_needs_a_reason_and_leaves_the_student_active(): void
    {
        $id = $this->apply()->json('data.id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/deferments/$id/reject")->assertStatus(422);
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/users/students/deferments/$id/reject", ['note' => 'No supporting evidence was provided.'])
            ->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame('ACTIVE', $this->student->fresh()->status);
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('id', $this->enrollmentId)->value('status'));
    }

    /** 2026-12-03: supporting documents on a request, seen only by the student and admins. */
    public function test_supporting_documents_are_uploaded_and_downloaded(): void
    {
        config(['filesystems.documents' => 'local']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $pdf = fn (string $n) => \Illuminate\Http\UploadedFile::fake()->create($n, 120, 'application/pdf');

        $res = $this->actingAs($this->student->user, 'api')->post('/api/v1/users/students/me/deferment', [
            'targetYear' => '2097/2098', 'reasonCategory' => 'HEALTH', 'reason' => 'I need surgery and six months to recover, as the report shows.',
            'documents' => [$pdf('medical-report.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertSame('medical-report.pdf', $res['documents'][0]['fileName']);

        $this->actingAs($this->student->user, 'api')->post("/api/v1/users/students/me/deferment/{$res['id']}/documents", [
            'documents' => [\Illuminate\Http\UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')],
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $more = $this->actingAs($this->student->user, 'api')->post("/api/v1/users/students/me/deferment/{$res['id']}/documents", [
            'documents' => [$pdf('letter.pdf')],
        ], ['Accept' => 'application/json'])->assertOk()->json('data.documents');
        $this->assertCount(2, $more);

        $path = '/api/v1'.$more[0]['downloadPath'];
        $this->actingAs($this->student->user, 'api')->get($path)->assertOk();
        $this->actingAs($this->sa, 'api')->get($path)->assertOk();
        $this->actingAs($this->user("ot{$this->u}", 'student'), 'api')->getJson($path)->assertForbidden();
    }
}
