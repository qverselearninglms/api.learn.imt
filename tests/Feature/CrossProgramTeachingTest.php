<?php

namespace Tests\Feature;

use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Course\ProgramCourse;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Cross-program teaching (A49) — tutors/HODs/deans are unscoped; their reach is what they teach or head. */
class CrossProgramTeachingTest extends TestCase
{
    use DatabaseTransactions;

    private int $seq = 0;

    private function uniq(): string
    {
        return 'CPT' . substr(md5(uniqid('', true)), 0, 8) . (++$this->seq);
    }

    private function makeUser(string $role, ?int $scopedMajorProgramId = null): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => ucfirst($role), 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id'), 'major_program_id' => $scopedMajorProgramId]);

        return $user->fresh();
    }

    public function test_a_tutor_only_sees_students_in_programs_they_teach(): void
    {
        $u = $this->uniq();
        $mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10), 'major_program_id' => $mp->id]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $taughtProgram = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Taught $u", 'code' => substr($u, 0, 8) . 'A', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $otherProgram = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Other $u", 'code' => substr($u, 0, 8) . 'B', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);

        $session = \App\Models\Academic\AcademicSession::query()->create(['major_program_id' => $mp->id, 'name' => "S $u", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $semester = \App\Models\Academic\Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30']);
        $course = Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);
        ProgramCourse::query()->create(['program_id' => $taughtProgram->id, 'course_id' => $course->id, 'is_required' => true]);
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);

        $tutorUser = $this->makeUser('tutor');
        $lecturer = Lecturer::query()->create(['user_id' => $tutorUser->id, 'staff_number' => 'STF' . $u, 'department_id' => $dept->id, 'designation' => 'Lecturer']);
        CourseOfferingLecturer::query()->create(['offering_id' => $offering->id, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);

        $mkStudent = function (Program $program) use ($u) {
            $su = $this->uniq();
            $studentUser = User::query()->create(['email' => "$su@test.local", 'username' => $su, 'first_name' => 'S', 'last_name' => $su, 'password_hash' => bcrypt('x')]);

            return Student::query()->create([
                'user_id' => $studentUser->id, 'matric_number' => "M$su", 'program_id' => $program->id,
                'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE',
            ]);
        };

        $inScope = $mkStudent($taughtProgram);
        $outOfScope = $mkStudent($otherProgram);

        $resp = $this->actingAs($tutorUser, 'api')->getJson('/api/v1/users/students')->assertOk();
        $ids = collect($resp->json('data'))->pluck('id')->all();

        self::assertContains($inScope->id, $ids);
        self::assertNotContains($outOfScope->id, $ids);
    }

    public function test_the_tutor_role_grant_is_always_unscoped_on_create(): void
    {
        $admin = $this->makeUser('admin');
        $u = $this->uniq();

        $resp = $this->actingAs($admin, 'api')->postJson('/api/v1/users/lecturers', [
            'email' => "$u@test.local", 'firstName' => 'New', 'lastName' => 'Tutor',
            'staffNumber' => "STF{$u}", 'designation' => 'Lecturer',
        ])->assertCreated();

        $newUserId = User::query()->where('email', "$u@test.local")->value('id');
        $grant = UserRole::query()->where('user_id', $newUserId)->whereHas('role', fn ($q) => $q->where('name', 'tutor'))->first();

        self::assertNotNull($grant);
        self::assertNull($grant->major_program_id);
        unset($resp);
    }
}
