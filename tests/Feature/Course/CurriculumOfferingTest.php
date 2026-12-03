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
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Modules\Course\Services\CourseService;
use App\Modules\Course\Services\CurriculumOfferingService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-25: courses belong to a level and a curriculum semester and stay
 * the same every session. Each session's offerings are made from that
 * curriculum (never by hand), and reuse the course's Moodle course.
 */
class CurriculumOfferingTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Program $program;

    private AcademicSession $current;

    private AcademicSession $next;

    private Semester $currentFirst;

    private Semester $nextFirst;

    private Semester $nextSecond;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'cu'.substr(md5(uniqid('', true)), 0, 8);

        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->current = AcademicSession::query()->create(['name' => substr("C$u", 0, 20), 'start_date' => now()->subMonths(8), 'end_date' => now()->addMonths(3), 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->currentFirst = Semester::query()->create(['academic_session_id' => $this->current->id, 'name' => 'First', 'start_date' => now()->subMonths(8), 'end_date' => now()->subMonths(3)]);
        Semester::query()->create(['academic_session_id' => $this->current->id, 'name' => 'Second', 'start_date' => now()->subMonths(2), 'end_date' => now()->addMonths(3)]);

        $this->next = AcademicSession::query()->create(['name' => substr("N$u", 0, 20), 'start_date' => now()->addMonths(4), 'end_date' => now()->addMonths(16), 'is_active' => false, 'major_program_id' => $mp->id]);
        // Second created before First: the term is the order by start date, not by id.
        $this->nextSecond = Semester::query()->create(['academic_session_id' => $this->next->id, 'name' => 'Second', 'start_date' => now()->addMonths(10), 'end_date' => now()->addMonths(16)]);
        $this->nextFirst = Semester::query()->create(['academic_session_id' => $this->next->id, 'name' => 'First', 'start_date' => now()->addMonths(4), 'end_date' => now()->addMonths(9)]);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);
    }

    private function course(string $code, ?int $curriculumSemester, bool $mapped = true): Course
    {
        $course = Course::query()->create(['code' => substr($code.substr($this->u, 2), 0, 15), 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'curriculum_semester' => $curriculumSemester]);
        if ($mapped) {
            ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => true]);
        }

        return $course;
    }

    private function offeringIn(Course $course, Semester $semester): ?CourseOffering
    {
        return CourseOffering::query()->where('course_id', $course->id)->where('semester_id', $semester->id)->first();
    }

    private function admin(): User
    {
        $user = User::query()->create(['email' => "{$this->u}a@test.local", 'username' => "{$this->u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_a_session_gets_each_course_in_its_curriculum_semester_once(): void
    {
        $first = $this->course('ECO101', 1);
        $second = $this->course('ECO102', 2);
        $unplaced = $this->course('ECO199', null);
        $unmapped = $this->course('ECO103', 1, mapped: false);

        $service = app(CurriculumOfferingService::class);
        $r = $service->generateForSession($this->next);
        $this->assertSame(2, $r['created']);
        $this->assertGreaterThanOrEqual(1, $r['notPlaced']);

        $this->assertNotNull($this->offeringIn($first, $this->nextFirst));
        $this->assertNotNull($this->offeringIn($second, $this->nextSecond));
        $this->assertNull($this->offeringIn($first, $this->nextSecond));
        $this->assertSame(0, CourseOffering::query()->whereIn('course_id', [$unplaced->id, $unmapped->id])->count());

        $this->assertSame(0, $service->generateForSession($this->next)['created'], 'running again creates nothing');
        $this->assertSame(1, CourseOffering::query()->where('course_id', $first->id)->where('semester_id', $this->nextFirst->id)->count());
    }

    public function test_a_new_sessions_offering_reuses_the_courses_moodle_course(): void
    {
        $course = $this->course('ECO111', 1);
        $old = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->current->id, 'semester_id' => $this->currentFirst->id, 'status' => 'OPEN']);
        $moodleId = 900000 + random_int(1, 99999);
        MoodleSyncCourse::query()->create(['course_offering_id' => $old->id, 'moodle_course_id' => $moodleId, 'moodle_short_name' => 'ECO111', 'moodle_full_name' => 'ECO111', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);

        $r = app(CurriculumOfferingService::class)->generateForSession($this->next);
        $this->assertSame(1, $r['linkedToMoodle']);

        $new = $this->offeringIn($course, $this->nextFirst);
        $this->assertSame($moodleId, (int) MoodleSyncCourse::query()->where('course_offering_id', $new->id)->value('moodle_course_id'));
        $this->assertSame($new->id, MoodleSyncCourse::currentFor($moodleId)?->course_offering_id, 'the newest session is current');
        $this->assertEqualsCanonicalizing([$old->id, $new->id], MoodleSyncCourse::offeringIdsFor($moodleId));

        // Pushing the new offering to Moodle reuses that course instead of making another.
        $third = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->current->id, 'semester_id' => Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'Second')->value('id'), 'status' => 'OPEN']);
        $link = app(MoodleSyncService::class)->pushCourse($third->id, $this->admin());
        $this->assertSame($moodleId, (int) $link->moodle_course_id);
    }

    public function test_mapping_a_placed_course_to_a_program_offers_it_in_sessions_that_have_not_ended(): void
    {
        $course = $this->course('ECO121', 2, mapped: false);

        app(CourseService::class)->assignToProgram($this->program->id, $course->id, true, $this->admin());

        $this->assertNotNull($this->offeringIn($course, $this->nextSecond));
        $this->assertNotNull($this->offeringIn($course, Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'Second')->first()));
    }

    public function test_an_admin_generates_from_the_offerings_screen_and_a_student_cannot(): void
    {
        $course = $this->course('ECO131', 1);

        $this->actingAs($this->admin(), 'api')->postJson('/api/v1/courses/offerings/generate', ['sessionId' => $this->next->id])
            ->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.sessions', 1);
        $this->assertNotNull($this->offeringIn($course, $this->nextFirst));

        $student = User::query()->create(['email' => "{$this->u}s@test.local", 'username' => "{$this->u}s", 'first_name' => 'S', 'last_name' => 'S', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $student->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $this->actingAs($student->fresh(), 'api')->postJson('/api/v1/courses/offerings/generate', [])->assertForbidden();
    }
}
