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
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-25: the admin Enrollment screen said "567 enrollment records" but
 * only ever showed the first 15. GET /enrollments pages, searches, and names
 * each row's student itself.
 */
class EnrollmentListTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_list_pages_searches_and_names_each_student(): void
    {
        $u = 'EL'.substr(md5(uniqid('', true)), 0, 8);
        $mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr($u, 0, 9).'P', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $session = AcademicSession::query()->create(['major_program_id' => $mp->id, 'name' => "S $u", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30']);
        $course = Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);

        for ($i = 1; $i <= 20; $i++) {
            $user = User::query()->create(['email' => "$u$i@test.local", 'username' => "$u$i", 'first_name' => "First$i", 'last_name' => "Last$i", 'password_hash' => bcrypt('x')]);
            $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u-$i", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE']);
            DB::table('student_enrollments')->insert(['student_id' => $student->id, 'offering_id' => $offering->id, 'semester_id' => $semester->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
        }

        $admin = User::query()->create(['email' => "{$u}a@test.local", 'username' => "{$u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);
        $admin = $admin->fresh();

        // Page 2 of 4, five rows, each naming its student.
        $page = $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments?offeringId={$offering->id}&limit=5&page=2")->assertOk();
        $page->assertJsonPath('meta.total', 20)->assertJsonPath('meta.page', 2)->assertJsonCount(5, 'data');
        $row = $page->json('data.0');
        $this->assertStringStartsWith("M$u-", $row['student']['matricNumber']);
        $this->assertStringStartsWith('First', $row['student']['user']['firstName']);
        $this->assertSame([], $row['offering']['lecturers']);

        // Search by matric number, by student name, by course code.
        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments?offeringId={$offering->id}&search=M$u-7")
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.student.matricNumber', "M$u-7");
        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments?offeringId={$offering->id}&search=Last13")
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments?search=C$u&limit=100")
            ->assertOk()->assertJsonPath('meta.total', 20);
    }
}
