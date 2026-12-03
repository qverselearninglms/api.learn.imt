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
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * 2026-11-29: old-portal results with no offering or registration. They are
 * listed (with names) once an offering exists, registrations are rebuilt
 * from them, GPA/CGPA recalculated; a matric number is corrected in the
 * portal and Moodle together; a wrong old-portal link is removed.
 */
class ResultsHistoryTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Program $program;

    private AcademicSession $y1;

    private AcademicSession $y2;

    private Semester $s1;

    private Level $l100;

    private User $admin;

    private User $super;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'rh'.substr(md5(uniqid('', true)), 0, 6);
        $this->l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->y1 = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now()->subMonths(23), 'end_date' => now()->subMonths(12), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $this->y2 = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => now()->subMonths(11), 'end_date' => now()->addMonth(), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $this->s1 = Semester::query()->create(['academic_session_id' => $this->y1->id, 'name' => 'First', 'start_date' => $this->y1->start_date, 'end_date' => $this->y1->start_date->copy()->addMonths(5)]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "Eco $u", 'code' => substr("E$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $this->admin = $this->user('admin');
        $this->super = $this->user('super_admin');
    }

    private function user(?string $role): User
    {
        $this->n++;
        $user = User::query()->create(['email' => "{$this->u}{$this->n}@test.local", 'username' => "{$this->u}{$this->n}", 'first_name' => 'Kemi', 'last_name' => "J{$this->n}", 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user;
    }

    private function student(string $matric): Student
    {
        $user = $this->user(null);
        $user->update(['username' => strtolower($matric)]);

        return Student::query()->create(['user_id' => $user->id, 'matric_number' => $matric, 'program_id' => $this->program->id, 'entry_mode' => 'UTME',
            'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $this->l100->id, 'entry_session_id' => $this->y1->id]);
    }

    /** A result as the Results step leaves it: no offering, no registration. */
    private function importedResult(Student $s, int $units, float $gp): Course
    {
        $course = Course::query()->create(['code' => substr("C{$this->u}".(++$this->n), 0, 15), 'title' => 'Intro', 'credit_units' => $units, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->l100->id, 'curriculum_semester' => 1]);
        DB::table('grades')->insert(['student_id' => $s->id, 'course_id' => $course->id, 'semester_id' => $this->s1->id, 'total_score' => 65, 'grade_point' => $gp,
            'status' => 'PUBLISHED', 'source' => 'MANUAL', 'created_at' => now(), 'updated_at' => now()]);

        return $course;
    }

    public function test_results_without_an_offering_are_listed_with_names_after_the_migration(): void
    {
        $s = $this->student("M{$this->u}");
        $course = $this->importedResult($s, 2, 4);
        $list = fn () => $this->actingAs($this->super, 'api')->getJson("/api/v1/results/grades?studentId={$s->id}")->assertOk()->json('data');
        $this->assertCount(0, $list(), 'no offering: hidden');

        (require base_path('database/migrations/2026_11_29_000002_add_offerings_for_graded_courses.php'))->up();

        $rows = $list();
        $this->assertCount(1, $rows);
        $this->assertSame('Kemi', $rows[0]['student']['user']['firstName']);
        $this->assertSame("M{$this->u}", $rows[0]['student']['matricNumber']);
        $this->assertSame($course->code, $rows[0]['course']['code']);
        $this->assertSame($this->y1->name, $rows[0]['semester']['academicSession']['name']);
        $this->assertSame('CLOSED', DB::table('course_offerings')->where('course_id', $course->id)->value('status'));
    }

    public function test_rebuild_from_results_registers_the_graded_courses_and_gpa_is_recalculated(): void
    {
        $s = $this->student("M{$this->u}");
        $a = $this->importedResult($s, 2, 5);
        $this->importedResult($s, 3, 3);

        $check = fn () => collect($this->actingAs($this->admin, 'api')->getJson("/api/v1/users/students/records-check?upToSessionId={$this->y2->id}&majorProgramId={$this->mp->id}")
            ->assertOk()->json('data.students'))->keyBy('studentId')->get($s->id);
        $flag = collect($check()['flags'])->firstWhere('code', 'NO_REGISTRATIONS');
        $this->assertSame('RESULTS', $flag['fix'] ?? null, 'results there: rebuild from them, not the curriculum');

        $fix = fn (string $action) => $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => $action, 'studentIds' => [$s->id], 'upToSessionId' => $this->y2->id])->assertOk()->json('data');
        $r = $fix('rebuild_from_results');
        $this->assertSame(2, $r['details'][0]['registrationsAdded'], json_encode($r));
        $this->assertSame(2, DB::table('student_enrollments')->where('student_id', $s->id)->where('source', 'HISTORY')->count());
        $this->assertTrue(DB::table('student_session_standings')->where('student_id', $s->id)->where('academic_session_id', $this->y1->id)->where('level_id', $this->l100->id)->exists());
        $this->assertNotContains('NO_REGISTRATIONS', array_column($check()['flags'], 'code'));

        $this->assertSame(0, $fix('rebuild_from_results')['details'][0]['registrationsAdded'], 'again: nothing new');

        $g = $fix('recalculate_gpa')['details'][0];
        $this->assertEquals(3.8, $g['cgpa']);   // (2x5 + 3x3) / 5
        $this->assertEquals(3.8, (float) DB::table('students')->where('id', $s->id)->value('current_cgpa'));
        $this->assertEquals(3.8, (float) DB::table('cgpa_history')->where('student_id', $s->id)->where('semester_id', $this->s1->id)->value('gpa'));
        $this->assertEquals(3.8, (float) DB::table('student_session_standings')->where('student_id', $s->id)->where('academic_session_id', $this->y1->id)->value('gpa'));
        $this->assertNotNull($a->id);
    }

    public function test_matric_number_change_renames_the_moodle_account_too(): void
    {
        $s = $this->student("2025{$this->n}54");
        DB::table('moodle_sync_users')->insert(['user_id' => $s->user_id, 'moodle_user_id' => 770000 + $this->n, 'moodle_username' => strtolower($s->matric_number),
            'moodle_role' => 'student', 'sync_status' => 'SYNCED', 'sync_direction' => 'BIDIRECTIONAL']);
        $moodleId = 770000 + $this->n;
        $new = "2024{$this->n}54";
        $this->mock(MoodleApiClient::class, function (MockInterface $m) use ($moodleId, $new, $s) {
            $m->shouldReceive('getUsersByField')->with('id', [$moodleId])->andReturn([['id' => $moodleId, 'username' => strtolower($s->matric_number)]]);
            $m->shouldReceive('getUsersByField')->with('username', [$new])->andReturn([]);
            $m->shouldReceive('updateUsers')->once()->with([['id' => $moodleId, 'username' => $new]])->andReturn([]);
        });
        $old = $s->matric_number;

        $r = $this->actingAs($this->admin, 'api')->postJson("/api/v1/users/students/{$s->id}/matric-number", ['matricNumber' => $new, 'updateMoodle' => true])->assertOk()->json('data');
        $this->assertSame($new, $r['moodle']['to']);
        $s->refresh();
        $this->assertSame($new, $s->matric_number);
        $this->assertSame($old, $s->old_reg_number);
        $this->assertSame($new, $s->user->fresh()->username);
        $this->assertSame($new, DB::table('moodle_sync_users')->where('user_id', $s->user_id)->value('moodle_username'));
    }

    public function test_a_moodle_username_taken_by_someone_else_changes_nothing(): void
    {
        $s = $this->student("2025{$this->n}86");
        DB::table('moodle_sync_users')->insert(['user_id' => $s->user_id, 'moodle_user_id' => 780000 + $this->n, 'moodle_username' => 'x',
            'moodle_role' => 'student', 'sync_status' => 'SYNCED', 'sync_direction' => 'BIDIRECTIONAL']);
        $this->mock(MoodleApiClient::class, function (MockInterface $m) {
            $m->shouldReceive('getUsersByField')->with('id', \Mockery::any())->andReturn([['id' => 1, 'username' => 'x']]);
            $m->shouldReceive('getUsersByField')->with('username', \Mockery::any())->andReturn([['id' => 999999]]);
            $m->shouldNotReceive('updateUsers');
        });
        $old = $s->matric_number;

        $this->actingAs($this->admin, 'api')->postJson("/api/v1/users/students/{$s->id}/matric-number", ['matricNumber' => "2024{$this->n}86", 'updateMoodle' => true])->assertStatus(409);
        $this->assertSame($old, $s->fresh()->matric_number);
    }

    public function test_a_wrong_old_portal_link_is_listed_and_removed(): void
    {
        $s = $this->student("M{$this->u}");
        $email = $s->user->email;
        $oldId = (string) random_int(800_000, 899_999);
        DB::table('legacy_archive_rows')->insert(['legacy_table' => 'users', 'legacy_id' => $oldId, 'row_hash' => str_repeat('b', 64),
            'data' => json_encode(['first_name' => 'Emmanuel', 'last_name' => 'Eni', 'email' => "eni{$this->u}@old.test", 'reg_number' => $s->matric_number])]);
        foreach (['user' => ['users', $s->user_id], 'student' => ['students', $s->id]] as $entity => [$table, $id]) {
            DB::table('legacy_id_map')->insert(['legacy_table' => 'users', 'legacy_id' => $oldId, 'entity' => $entity, 'new_table' => $table, 'new_id' => $id]);
        }

        $rows = $this->actingAs($this->super, 'api')->getJson('/api/v1/system/legacy-migration/payments/person?email='.urlencode($email))->assertOk()->json('data.oldPortalRows');
        $row = collect($rows)->firstWhere('legacyId', $oldId);
        $this->assertSame('Emmanuel Eni', preg_replace('/\s+/', ' ', $row['name']));
        $this->assertFalse($row['emailMatches']);

        $this->actingAs($this->super, 'api')->postJson('/api/v1/system/legacy-migration/links/unlink', ['userId' => $s->user_id, 'legacyTable' => 'users', 'legacyId' => $oldId])
            ->assertOk()->assertJsonPath('data.removed', 2);
        $this->assertFalse(DB::table('legacy_id_map')->where('legacy_table', 'users')->where('legacy_id', $oldId)->exists());
        $this->actingAs($this->admin, 'api')->postJson('/api/v1/system/legacy-migration/links/unlink', ['userId' => $s->user_id, 'legacyTable' => 'users', 'legacyId' => $oldId])->assertStatus(403);
    }
}
