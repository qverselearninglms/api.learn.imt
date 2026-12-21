<?php

namespace Tests\Feature\AI;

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
use App\Models\User\Lecturer;
use App\Models\User\Student;
use App\Modules\AI\Services\AiGateway;
use App\Modules\AI\Services\FakeAiGateway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shared fixtures for the AI feature tests (2026-12-09): one course offering
 * with an enrolled student, an assigned tutor, an outsider student and a
 * super admin. The AI gateway is the scriptable fake unless a test swaps it.
 */
abstract class AiFeatureTestCase extends TestCase
{
    use DatabaseTransactions;

    protected string $u;
    protected FakeAiGateway $fake;
    protected int $offering;
    protected string $courseCode;
    protected User $student;
    protected User $outsider;
    protected User $tutor;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'ai'.substr(md5(uniqid('', true)), 0, 8);
        $this->fake = new FakeAiGateway();
        $this->app->instance(AiGateway::class, $this->fake);

        $mp = MajorProgram::query()->create(['code' => $this->u, 'name' => "MP {$this->u}"]);
        $faculty = Faculty::query()->create(['name' => "Fac {$this->u}", 'code' => substr($this->u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept {$this->u}", 'code' => substr($this->u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P {$this->u}", 'code' => substr($this->u, 0, 9).'P', 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $session = AcademicSession::query()->create(['major_program_id' => $mp->id, 'name' => "S {$this->u}", 'start_date' => now()->subMonth(), 'end_date' => now()->addYear()]);
        $semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(4)]);
        $this->courseCode = 'C'.strtoupper(substr($this->u, 2, 6));
        $course = Course::query()->create(['code' => $this->courseCode, 'title' => "Course {$this->u}", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);
        $this->offering = (int) CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $semester->id, 'status' => 'OPEN'])->id;

        $this->student = $this->user('st', 'student');
        $enrolled = Student::query()->create(['user_id' => $this->student->id, 'matric_number' => "M{$this->u}", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE']);
        DB::table('student_enrollments')->insert(['student_id' => $enrolled->id, 'offering_id' => $this->offering, 'semester_id' => $semester->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);

        $this->outsider = $this->user('ou', 'student');
        Student::query()->create(['user_id' => $this->outsider->id, 'matric_number' => "O{$this->u}", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE']);

        $this->tutor = $this->user('tu', 'tutor');
        $lecturer = Lecturer::query()->forceCreate(['user_id' => $this->tutor->id, 'staff_number' => "ST{$this->u}", 'designation' => 'Lecturer I']);
        DB::table('course_offering_lecturers')->insert(['offering_id' => $this->offering, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);

        $this->superAdmin = $this->user('sa', 'super_admin');
    }

    protected function user(string $prefix, string $role): User
    {
        $name = $prefix.$this->u;
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => ucfirst($prefix), 'last_name' => 'Tester', 'password_hash' => bcrypt('x')]);
        $roleId = Role::query()->firstOrCreate(['name' => $role], ['description' => $role])->id;
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $roleId]);

        return $user;
    }

    protected function acceptPrivacy(User $user): void
    {
        DB::table('ai_privacy_acceptances')->insert(['user_id' => $user->id, 'accepted_at' => now()]);
    }

    protected function readyDocument(string $text = 'Photosynthesis turns light into chemical energy in the chloroplast.', int $pages = 3): int
    {
        return (int) DB::table('ai_documents')->insertGetId([
            'course_offering_id' => $this->offering, 'source' => 'MOODLE', 'moodle_module_id' => '77', 'file_name' => 'Week 1 notes.pdf',
            'mime' => 'application/pdf', 'pages' => $pages, 'token_estimate' => 100, 'text' => $text, 'status' => 'READY',
            'ingested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, list<array<string, mixed>>> server-sent events by name */
    protected function events(string $body): array
    {
        $events = [];
        foreach (preg_split("/\n\n/", trim($body)) as $chunk) {
            if (!preg_match('/^event: (\w+)\ndata: (.*)$/s', $chunk, $m)) continue;
            $events[$m[1]][] = json_decode($m[2], true);
        }

        return $events;
    }

    /** Turn one feature fully on: kill switch off, enabled, a budget. */
    protected function enableFeature(string $feature, int $budgetMicros = 10_000_000): void
    {
        config(['ai.enabled' => true, 'services.anthropic.key' => 'test-key']);
        DB::table('ai_global_settings')->update(['kill_switch' => false, 'pilot_scope' => null, 'allowed_roles' => null]);
        DB::table('ai_feature_settings')->where('feature', $feature)->update(['enabled' => true, 'monthly_budget_usd_micros' => $budgetMicros, 'daily_user_limit' => 20, 'hard_stop' => true]);
    }
}
