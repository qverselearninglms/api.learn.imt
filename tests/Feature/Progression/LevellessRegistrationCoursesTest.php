<?php

namespace Tests\Feature\Progression;

use App\Models\Academic\AcademicSession;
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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-05: a certificate programme's students have no level (they get a
 * cohort instead), and the registration page listed no courses for them.
 * They now see their programme's curriculum offered this semester.
 */
class LevellessRegistrationCoursesTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Semester $semester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'lr'.substr(md5(uniqid('', true)), 0, 8);

        AcademicSession::query()->update(['is_active' => false]);
        Semester::query()->update(['is_active' => false]);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(5), 'is_active' => true, 'major_program_id' => $this->mp->id]);
        $this->semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(5), 'is_active' => true]);
    }

    private function program(string $category, string $tag): Program
    {
        return Program::query()->create(['department_id' => null, 'major_program_id' => $this->mp->id, 'program_category' => $category, 'name' => "Prog $tag {$this->u}", 'code' => substr("P$tag{$this->u}", 0, 20), 'degree_type' => 'Cert', 'duration_years' => 1, 'min_credit_units' => 1]);
    }

    /** A course placed at a level (as a course group places it) on $program's curriculum, offered this semester. */
    private function offering(Program $program, string $tag): CourseOffering
    {
        $course = Course::query()->create(['code' => substr("C$tag{$this->u}", 0, 15), 'title' => "Course $tag", 'credit_units' => 1, 'course_type' => 'GENERAL', 'level_id' => DB::table('levels')->value('id')]);
        ProgramCourse::query()->create(['program_id' => $program->id, 'course_id' => $course->id, 'is_required' => true]);

        return CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->semester->academic_session_id, 'semester_id' => $this->semester->id, 'status' => 'OPEN']);
    }

    /** An active student of $program with no level. */
    private function student(Program $program, string $tag): User
    {
        $u = $this->u.$tag;
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'S', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $program->id, 'current_level_id' => null, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE']);

        return $user->fresh();
    }

    private function levelCourseOfferingIds(User $user): array
    {
        return collect($this->actingAs($user, 'api')->getJson('/api/v1/me/registration-context')->assertOk()
            ->assertJsonPath('data.semester.id', $this->semester->id)
            ->json('data.level_courses'))->pluck('offering_id')->all();
    }

    public function test_a_certificate_student_without_a_level_sees_their_programme_courses(): void
    {
        $certificate = $this->program('CERTIFICATE', 'c');
        $own = $this->offering($certificate, 'o');
        $this->offering($this->program('CERTIFICATE', 'x'), 'x');

        $ids = $this->levelCourseOfferingIds($this->student($certificate, 'a'));

        $this->assertSame([$own->id], $ids, 'only their own programme\'s course, not another programme\'s');
    }

    public function test_the_context_names_a_certificate_students_cohort(): void
    {
        $certificate = $this->program('CERTIFICATE', 'h');
        $cohortId = (int) DB::table('cohorts')->insertGetId(['program_id' => $certificate->id, 'code' => substr("ND{$this->u}", 0, 20), 'name' => 'ND 2026-2027', 'start_date' => now()->toDateString(), 'end_date' => now()->addMonths(6)->toDateString()]);
        $user = $this->student($certificate, 'e');
        Student::query()->where('user_id', $user->id)->update(['current_cohort_id' => $cohortId]);

        $this->actingAs($user, 'api')->getJson('/api/v1/me/registration-context')->assertOk()
            ->assertJsonPath('data.student.level', null)
            ->assertJsonPath('data.student.cohort.id', $cohortId)
            ->assertJsonPath('data.student.cohort.name', 'ND 2026-2027');
    }

    public function test_a_level_based_student_without_a_level_still_sees_none(): void
    {
        $diploma = $this->program('DIPLOMA', 'd');
        $this->offering($diploma, 'd');

        $this->assertSame([], $this->levelCourseOfferingIds($this->student($diploma, 'b')));
    }
}
