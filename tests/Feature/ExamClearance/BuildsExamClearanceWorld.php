<?php

namespace Tests\Feature\ExamClearance;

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
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Progression\PromotionPolicy;
use App\Models\User;
use App\Models\User\Student;

/**
 * One major program with a past session and a current two-semester session,
 * a program, a 100-level tuition fee type and an offering in each current
 * semester. Everything is created inside the test's transaction.
 */
trait BuildsExamClearanceWorld
{
    protected MajorProgram $mp;
    protected AcademicSession $priorSession;
    protected AcademicSession $session;
    protected Semester $first;
    protected Semester $second;
    protected Program $program;
    protected Level $level;
    protected FeeType $tuition;
    protected CourseOffering $offeringFirst;
    protected CourseOffering $offeringSecond;

    protected function uniq(): string
    {
        return 'ec' . substr(md5(uniqid('', true)), 0, 8);
    }

    protected function buildWorld(): void
    {
        $u = $this->uniq();
        // Other tests' / real tuition fee types must not leak into this world (rolled back with the transaction).
        FeeType::query()->where('category', 'TUITION')->update(['is_active' => false]);

        $this->mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);
        $this->level = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);

        $this->priorSession = AcademicSession::query()->create(['major_program_id' => $this->mp->id, 'name' => "P-$u", 'start_date' => '2024-09-01', 'end_date' => '2025-07-31']);
        $this->session = AcademicSession::query()->create(['major_program_id' => $this->mp->id, 'name' => "C-$u", 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'is_active' => true]);
        $this->first = Semester::query()->create(['academic_session_id' => $this->session->id, 'name' => 'First Semester', 'start_date' => '2025-09-01', 'end_date' => '2026-01-31', 'is_active' => true]);
        $this->second = Semester::query()->create(['academic_session_id' => $this->session->id, 'name' => 'Second Semester', 'start_date' => '2026-02-01', 'end_date' => '2026-07-31']);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10), 'major_program_id' => $this->mp->id]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "Prog $u", 'code' => substr($u, 0, 10), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);

        $this->tuition = FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 100000, 'is_active' => true, 'major_program_id' => $this->mp->id, 'program_id' => $this->program->id, 'level_id' => $this->level->id, 'student_type' => 'ALL', 'is_mandatory' => true]);

        $course = Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level->id, 'owning_department_id' => $dept->id]);
        ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => true]);
        $this->offeringFirst = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->session->id, 'semester_id' => $this->first->id, 'status' => 'OPEN']);
        $this->offeringSecond = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->session->id, 'semester_id' => $this->second->id, 'status' => 'OPEN']);

        PromotionPolicy::forMajorProgram($this->mp->id);
    }

    protected function makeStudent(bool $enrol = true): Student
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Stu', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $student = Student::query()->create([
            'user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $this->program->id, 'current_level_id' => $this->level->id,
            'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2024-09-01', 'status' => 'ACTIVE',
        ]);
        if ($enrol) {
            foreach ([$this->offeringFirst, $this->offeringSecond] as $offering) {
                StudentEnrollment::query()->create(['student_id' => $student->id, 'offering_id' => $offering->id, 'semester_id' => $offering->semester_id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
            }
        }

        return $student;
    }

    protected function invoice(Student $student, float $amount, float $paid, ?AcademicSession $session = null, ?string $status = null): Invoice
    {
        $status ??= match (true) {
            $paid >= $amount => 'PAID',
            $paid > 0 => 'PARTIALLY_PAID',
            default => 'PENDING',
        };

        return Invoice::query()->create([
            'user_id' => $student->user_id, 'student_id' => $student->id, 'session_id' => ($session ?? $this->session)->id,
            'invoice_number' => 'INV-' . $this->uniq(), 'fee_type_id' => $this->tuition->id,
            'amount' => $amount, 'amount_paid' => $paid, 'due_date' => now(), 'status' => $status, 'issued_by' => $student->user_id,
        ]);
    }

    protected function staff(string $role, ?int $majorProgramId = null): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => ucfirst($role), 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id'), 'major_program_id' => $majorProgramId]);

        return $user->fresh();
    }

    protected function setPolicy(array $values): void
    {
        PromotionPolicy::forMajorProgram($this->mp->id)->update($values);
    }
}
