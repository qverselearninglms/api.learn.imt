<?php

namespace Tests\Feature\Enrollment;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** B24.2/B24.7 — a student may only enrol in their own programme's courses, and every rejection carries a code. */
class EnrollmentTest extends TestCase
{
    use DatabaseTransactions;

    private int $seq = 0;

    private function uniq(): string
    {
        return 'ENR' . substr(md5(uniqid('', true)), 0, 8) . (++$this->seq);
    }

    private function admin(): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_a_student_cannot_enrol_in_another_programmes_course(): void
    {
        $u = $this->uniq();
        $mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10), 'major_program_id' => $mp->id]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);

        $ownProgram = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Own $u", 'code' => substr($u, 0, 8) . 'A', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $otherProgram = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Other $u", 'code' => substr($u, 0, 8) . 'B', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);

        $session = AcademicSession::query()->create(['major_program_id' => $mp->id, 'name' => "S $u", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30']);

        $foreignCourse = Course::query()->create(['code' => "F$u", 'title' => "Foreign $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);
        ProgramCourse::query()->create(['program_id' => $otherProgram->id, 'course_id' => $foreignCourse->id, 'is_required' => true]);
        $foreignOffering = CourseOffering::query()->create(['course_id' => $foreignCourse->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);

        $ownCourse = Course::query()->create(['code' => "O$u", 'title' => "Own $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);
        ProgramCourse::query()->create(['program_id' => $ownProgram->id, 'course_id' => $ownCourse->id, 'is_required' => true]);
        $ownOffering = CourseOffering::query()->create(['course_id' => $ownCourse->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);

        $su = $this->uniq();
        $studentUser = User::query()->create(['email' => "$su@test.local", 'username' => $su, 'first_name' => 'S', 'last_name' => $su, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $studentUser->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $student = Student::query()->create([
            'user_id' => $studentUser->id, 'matric_number' => "M$su", 'program_id' => $ownProgram->id,
            'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE',
        ]);

        // B24.2 — live bug: a student could enrol in any offering at all, including a course
        // that belongs to a different programme entirely.
        $this->actingAs($studentUser, 'api')->postJson('/api/v1/enrollments', [
            'studentId' => $student->id, 'offeringId' => $foreignOffering->id, 'semesterId' => $semester->id,
        ])->assertStatus(403)->assertJsonPath('code', 'COURSE_OUTSIDE_PROGRAM');

        // their own programme's course still works.
        $this->actingAs($studentUser, 'api')->postJson('/api/v1/enrollments', [
            'studentId' => $student->id, 'offeringId' => $ownOffering->id, 'semesterId' => $semester->id,
        ])->assertCreated();

        // B24.7 — a duplicate enrolment now carries a code too.
        $this->actingAs($studentUser, 'api')->postJson('/api/v1/enrollments', [
            'studentId' => $student->id, 'offeringId' => $ownOffering->id, 'semesterId' => $semester->id,
        ])->assertStatus(409)->assertJsonPath('code', 'ALREADY_ENROLLED');
    }
}
