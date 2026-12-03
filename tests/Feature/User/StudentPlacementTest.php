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
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\LegacyMigration\Reconcile\MoodleEvidenceSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-26: a student's placement (level, admission session, matric, old
 * reg, ...) seen and corrected one by one or by CSV, and their history
 * rebuilt from Moodle into the right sessions and semesters.
 */
class StudentPlacementTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $sa;

    private Program $program;

    private AcademicSession $y1;

    private AcademicSession $y2;

    private Student $student;

    private array $moodle = [];

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'pl'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa$u", 'super_admin');
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->y1 = AcademicSession::query()->create(['name' => '1991/1992', 'start_date' => '1991-10-01', 'end_date' => '1992-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->y2 = AcademicSession::query()->create(['name' => '1992/1993', 'start_date' => '1992-10-01', 'end_date' => '1993-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        foreach ([$this->y1, $this->y2] as $s) {
            $y = (int) substr($s->name, 0, 4);
            Semester::query()->create(['academic_session_id' => $s->id, 'name' => 'First', 'start_date' => "$y-10-01", 'end_date' => ($y + 1).'-02-28']);
            Semester::query()->create(['academic_session_id' => $s->id, 'name' => 'Second', 'start_date' => ($y + 1).'-03-01', 'end_date' => ($y + 1).'-09-30']);
        }
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('Q'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);

        $user = $this->user("st$u", 'student');
        $this->student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "MAT$u", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE',
            'admission_date' => '1991-10-01', 'status' => 'ACTIVE', 'current_level_id' => $this->level(100)]);

        $this->mock(MoodleEvidenceSource::class, fn ($m) => $m->shouldReceive('forUsers')->andReturnUsing(fn () => $this->moodle));
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function level(int $n): int
    {
        return (int) Level::query()->where('numeric_value', $n)->value('id');
    }

    private function url(string $tail = ''): string
    {
        return "/api/v1/users/students/{$this->student->id}/$tail";
    }

    public function test_an_admin_corrects_a_students_placement_with_a_reason(): void
    {
        $this->actingAs($this->sa, 'api')->getJson($this->url('placement'))->assertOk()
            ->assertJsonPath('data.levelNumber', 100)->assertJsonPath('data.matricNumber', "MAT{$this->u}");

        $this->actingAs($this->sa, 'api')->putJson($this->url('placement'), ['levelNumber' => 200])->assertStatus(422);

        $res = $this->actingAs($this->sa, 'api')->putJson($this->url('placement'), [
            'levelNumber' => 200, 'entrySessionId' => $this->y1->id, 'oldRegNumber' => "OLD{$this->u}", 'entryMode' => 'DIRECT_ENTRY', 'reason' => 'Direct entry, admitted 1991',
        ])->assertOk()->json('data');
        $this->assertSame(200, $res['levelNumber']);
        $this->assertSame($this->y1->id, $res['admissionSession']['id']);
        $this->assertSame("OLD{$this->u}", $res['oldRegNumber']);
        $this->assertSame('DIRECT_ENTRY', $res['entryMode']);
        $this->assertArrayHasKey('levelNumber', $res['changed']);

        $this->actingAs($this->user('x'.$this->u, 'student'), 'api')->getJson($this->url('placement'))->assertForbidden();
    }

    public function test_a_csv_previews_then_applies_placements(): void
    {
        $csv = "student,level,admission_session,old_reg_number\n"
            ."MAT{$this->u},200,1992/1993,R{$this->u}\n"
            ."nobody{$this->u},100,,\n";
        $file = fn () => UploadedFile::fake()->createWithContent('placements.csv', $csv);

        $preview = $this->actingAs($this->sa, 'api')->post('/api/v1/users/students/placement/import', ['file' => $file()], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame(1, $preview['summary']['changes']);
        $this->assertSame(1, $preview['summary']['errors']);
        $this->assertSame(0, $preview['summary']['applied']);
        $this->assertSame(100, (int) DB::table('levels')->where('id', $this->student->fresh()->current_level_id)->value('numeric_value'), 'preview changes nothing');

        $done = $this->actingAs($this->sa, 'api')->post('/api/v1/users/students/placement/import', ['file' => $file(), 'apply' => 1, 'reason' => 'Registry list'], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame(1, $done['summary']['applied']);
        $s = $this->student->fresh();
        $this->assertSame($this->level(200), (int) $s->current_level_id);
        $this->assertSame($this->y2->id, (int) $s->entry_session_id);
        $this->assertSame("R{$this->u}", $s->old_reg_number);
    }

    public function test_history_is_rebuilt_from_moodle_into_the_right_sessions(): void
    {
        $u = $this->u;
        $link = function (string $code, int $level, int $sem) use ($u) {
            $course = Course::query()->create(['code' => substr($code.$u, 0, 15), 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level($level), 'curriculum_semester' => $sem]);
            // Its first offering, already linked to Moodle (the course is reused every session).
            $semester = Semester::query()->where('academic_session_id', $this->y2->id)->orderBy('start_date')->skip($sem - 1)->first();
            $off = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->y2->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);
            $moodleId = 700000 + random_int(1, 99999);
            MoodleSyncCourse::query()->create(['course_offering_id' => $off->id, 'moodle_course_id' => $moodleId, 'moodle_short_name' => $code, 'moodle_full_name' => $code, 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);

            return [$course, $moodleId];
        };
        [$c101, $m101] = $link('A101', 100, 1);
        [$c202, $m202] = $link('A202', 200, 2);
        $this->moodle = [$this->student->user_id => ['moodleUserId' => 5, 'lastAccess' => null, 'courses' => [
            ['moodleCourseId' => $m101, 'name' => 'A101', 'grade' => 71.0, 'enrolledAt' => '1991-11-05T10:00:00+00:00'],
            ['moodleCourseId' => $m202, 'name' => 'A202', 'grade' => null, 'enrolledAt' => '1993-04-02T10:00:00+00:00'],
        ]]];

        $r = $this->actingAs($this->sa, 'api')->postJson($this->url('history/rebuild'))->assertOk()->json('data');
        $this->assertSame(2, $r['enrollmentsAdded'], json_encode($r['skipped']));
        $this->assertSame(2, $r['standingsAdded']);

        $y1First = Semester::query()->where('academic_session_id', $this->y1->id)->where('name', 'First')->value('id');
        $this->assertTrue(DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')
            ->where('e.student_id', $this->student->id)->where('o.course_id', $c101->id)->where('e.semester_id', $y1First)->exists(), 'A101 in 1991/1992 first semester');
        $y1Standing = DB::table('student_session_standings')->where('student_id', $this->student->id)->where('academic_session_id', $this->y1->id)->first();
        $this->assertSame($this->level(100), (int) $y1Standing->level_id);
        $this->assertSame('PROMOTED', $y1Standing->outcome);
        $this->assertSame('FINALIZED', $y1Standing->state);

        $history = collect($r['placement']['history'])->keyBy('name');
        $this->assertSame(100, $history['1991/1992']['level']);
        $this->assertSame(200, $history['1992/1993']['level']);
        $first = collect($history['1991/1992']['semesters'])->firstWhere('name', 'First');
        $this->assertSame(71.0, (float) $first['courses'][0]['moodleGrade']);

        // Running again adds nothing.
        $again = $this->actingAs($this->sa, 'api')->postJson($this->url('history/rebuild'))->assertOk()->json('data');
        $this->assertSame(0, $again['enrollmentsAdded']);
    }
}
