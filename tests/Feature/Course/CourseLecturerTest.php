<?php

namespace Tests\Feature\Course;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseLecturer;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Course\ProgramCourse;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Modules\Course\Services\CurriculumOfferingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-27: lecturers are assigned to courses, not to one session's
 * offering. A course lecturer teaches its offerings in every session that
 * hasn't ended, including later sessions' offerings; ended sessions keep
 * who actually taught them. A lecturer can teach many courses (any level,
 * either semester) and a course can have many lecturers.
 */
class CourseLecturerTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Program $program;

    private Department $dept;

    /** @var array<string, Semester> first semester of: past, current, next */
    private array $first = [];

    private Semester $currentSecond;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'cl'.substr(md5(uniqid('', true)), 0, 8);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);

        foreach (['past' => [-20, -8], 'current' => [-8, 4], 'next' => [4, 16]] as $key => [$from, $to]) {
            $session = AcademicSession::query()->create(['name' => substr(strtoupper($key[0]).$u, 0, 20), 'start_date' => now()->addMonths($from), 'end_date' => now()->addMonths($to),
                'is_active' => $key === 'current', 'major_program_id' => $this->mp->id]);
            $this->first[$key] = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => now()->addMonths($from), 'end_date' => now()->addMonths($from + 5)]);
            if ($key === 'current') {
                $this->currentSecond = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'Second', 'start_date' => now()->addMonths($from + 6), 'end_date' => now()->addMonths($to)]);
            }
        }

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $this->dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $this->dept->id, 'major_program_id' => $this->mp->id, 'name' => "Eco $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);
    }

    private function course(string $code, int $curriculumSemester): Course
    {
        $course = Course::query()->create(['code' => substr($code.substr($this->u, 2), 0, 15), 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'curriculum_semester' => $curriculumSemester]);
        ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => true]);

        return $course;
    }

    /** @return array<string, CourseOffering> offerings in the past, current and next session's first semester */
    private function offerings(Course $course): array
    {
        $out = [];
        foreach ($this->first as $key => $semester) {
            $out[$key] = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $semester->academic_session_id, 'semester_id' => $semester->id, 'status' => 'OPEN']);
        }

        return $out;
    }

    private function user(string $suffix, ?string $role): User
    {
        $user = User::query()->create(['email' => "{$this->u}$suffix@test.local", 'username' => "{$this->u}$suffix", 'first_name' => 'F', 'last_name' => $suffix, 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user->fresh();
    }

    private function lecturer(string $suffix): Lecturer
    {
        return Lecturer::query()->create(['user_id' => $this->user($suffix, 'tutor')->id, 'staff_number' => substr("S$suffix{$this->u}", 0, 30), 'department_id' => $this->dept->id, 'designation' => 'Lecturer']);
    }

    private function teaches(Lecturer $l, CourseOffering $o): bool
    {
        return CourseOfferingLecturer::query()->where('offering_id', $o->id)->where('lecturer_id', $l->id)->exists();
    }

    public function test_a_course_lecturer_teaches_every_session_that_has_not_ended(): void
    {
        $course = $this->course('ECO203', 1);
        $o = $this->offerings($course);
        $lecturer = $this->lecturer('a');

        $this->actingAs($this->user('adm', 'admin'), 'api')
            ->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id, 'role' => 'primary'])
            ->assertCreated()
            ->assertJsonPath('data.courseId', $course->id)
            ->assertJsonPath('data.course.curriculumSemester', 1);

        $this->assertTrue($this->teaches($lecturer, $o['current']));
        $this->assertTrue($this->teaches($lecturer, $o['next']));
        $this->assertFalse($this->teaches($lecturer, $o['past']), 'an ended session keeps who taught it');
    }

    public function test_many_courses_per_lecturer_and_many_lecturers_per_course(): void
    {
        $eco203 = $this->course('ECO203', 1);
        $eco102 = $this->course('ECO102', 2);
        $o203 = $this->offerings($eco203);
        $o102 = CourseOffering::query()->create(['course_id' => $eco102->id, 'academic_session_id' => $this->currentSecond->academic_session_id, 'semester_id' => $this->currentSecond->id, 'status' => 'OPEN']);
        [$a, $b] = [$this->lecturer('a'), $this->lecturer('b')];
        $admin = $this->user('adm', 'admin');

        foreach ([[$eco203, $a, 'primary'], [$eco102, $a, 'primary'], [$eco203, $b, 'assistant']] as [$course, $lecturer, $role]) {
            $this->actingAs($admin, 'api')->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id, 'role' => $role])->assertCreated();
        }
        $this->actingAs($admin, 'api')->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $eco203->id, 'lecturerId' => $a->id])->assertStatus(409);

        $this->assertTrue($this->teaches($a, $o203['current']) && $this->teaches($b, $o203['current']));
        $this->assertTrue($this->teaches($a, $o102));
        $this->assertSame('assistant', CourseOfferingLecturer::query()->where('offering_id', $o203['next']->id)->where('lecturer_id', $b->id)->value('role'));

        $mine = $this->actingAs($admin, 'api')->getJson('/api/v1/courses/lecturer-assignments?lecturerId='.$a->id)->assertOk()->json('data');
        $this->assertCount(2, $mine);

        $courses = collect($this->actingAs($admin, 'api')->getJson('/api/v1/courses/lecturer-assignments/courses?majorProgramId='.$this->mp->id)->assertOk()->json('data'));
        $this->assertCount(2, $courses->firstWhere('id', $eco203->id)['lecturers']);
    }

    public function test_a_later_sessions_new_offering_takes_the_course_lecturers(): void
    {
        $course = $this->course('ECO203', 1);
        $lecturer = $this->lecturer('a');
        $this->actingAs($this->user('adm', 'admin'), 'api')->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id])->assertCreated();

        $later = AcademicSession::query()->create(['name' => substr('L'.$this->u, 0, 20), 'start_date' => now()->addMonths(17), 'end_date' => now()->addMonths(28), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $semester = Semester::query()->create(['academic_session_id' => $later->id, 'name' => 'First', 'start_date' => now()->addMonths(17), 'end_date' => now()->addMonths(22)]);
        app(CurriculumOfferingService::class)->generateForSession($later);

        $offering = CourseOffering::query()->where('course_id', $course->id)->where('semester_id', $semester->id)->firstOrFail();
        $this->assertTrue($this->teaches($lecturer, $offering));
    }

    public function test_changing_the_role_and_removing_only_touch_sessions_that_have_not_ended(): void
    {
        $course = $this->course('ECO203', 1);
        $o = $this->offerings($course);
        $lecturer = $this->lecturer('a');
        CourseOfferingLecturer::query()->create(['offering_id' => $o['past']->id, 'lecturer_id' => $lecturer->id, 'role' => 'primary', 'created_at' => now()]);
        $admin = $this->user('adm', 'admin');
        $id = $this->actingAs($admin, 'api')->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id])->json('data.id');

        $this->actingAs($admin, 'api')->patchJson("/api/v1/courses/lecturer-assignments/$id", ['role' => 'tutorial'])->assertOk()->assertJsonPath('data.role', 'tutorial');
        $this->assertSame('tutorial', CourseOfferingLecturer::query()->where('offering_id', $o['current']->id)->where('lecturer_id', $lecturer->id)->value('role'));
        $this->assertSame('primary', CourseOfferingLecturer::query()->where('offering_id', $o['past']->id)->where('lecturer_id', $lecturer->id)->value('role'));

        $this->actingAs($admin, 'api')->deleteJson("/api/v1/courses/lecturer-assignments/$id")->assertNoContent();
        $this->assertNull(CourseLecturer::query()->find($id));
        $this->assertFalse($this->teaches($lecturer, $o['current']));
        $this->assertFalse($this->teaches($lecturer, $o['next']));
        $this->assertTrue($this->teaches($lecturer, $o['past']), 'an ended session keeps who taught it');
    }

    public function test_the_tutor_course_list_can_show_only_the_active_session(): void
    {
        $course = $this->course('ECO203', 1);
        $o = $this->offerings($course);
        $lecturer = $this->lecturer('a');
        $admin = $this->user('adm', 'admin');
        $this->actingAs($admin, 'api')->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id])->assertCreated();

        $ids = collect($this->actingAs($admin, 'api')->getJson("/api/v1/courses/offerings?lecturerId={$lecturer->id}&activeSession=1")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$o['current']->id], $ids);
    }

    public function test_only_admins_assign(): void
    {
        $course = $this->course('ECO203', 1);
        $lecturer = $this->lecturer('a');
        $this->actingAs($this->user('t', 'tutor'), 'api')
            ->postJson('/api/v1/courses/lecturer-assignments', ['courseId' => $course->id, 'lecturerId' => $lecturer->id])->assertForbidden();
    }
}
