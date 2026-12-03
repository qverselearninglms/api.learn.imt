<?php

namespace Tests\Feature\User;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-26: students missing programme details (no programme choice, or
 * one with gaps, or no admission session) are listed and filled in bulk;
 * the super admin can remove or set Moodle's Alternate login URL.
 */
class StudentProgrammeDetailsTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $admin;

    private Program $program;

    private AcademicSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'pd'.substr(md5(uniqid('', true)), 0, 8);
        $this->admin = $this->user("ad$u", 'admin');
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->session = AcademicSession::query()->create(['name' => '1981/1982', 'start_date' => '1981-10-01', 'end_date' => '1982-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('D'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('secret-123'), 'is_active' => true]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function student(string $tag, ?int $entrySessionId): Student
    {
        $user = $this->user($tag.$this->u, 'student');

        return Student::query()->create(['user_id' => $user->id, 'matric_number' => strtoupper($tag).$this->u, 'program_id' => $this->program->id, 'entry_mode' => 'DIRECT_ENTRY',
            'mode_of_study' => 'DISTANCE', 'admission_date' => '1981-10-01', 'status' => 'ACTIVE', 'entry_session_id' => $entrySessionId]);
    }

    public function test_students_with_missing_details_are_listed_and_filled(): void
    {
        $none = $this->student('no', null);
        $gaps = $this->student('ga', $this->session->id);
        DB::table('admission_program_choices')->insert(['user_id' => $gaps->user_id, 'session_id' => $this->session->id, 'program_id' => null, 'entry_mode' => null,
            'study_mode' => 'online', 'created_at' => now(), 'updated_at' => now()]);
        $done = $this->student('ok', $this->session->id);
        DB::table('admission_program_choices')->insert(['user_id' => $done->user_id, 'session_id' => $this->session->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME',
            'study_mode' => 'online', 'created_at' => now(), 'updated_at' => now()]);

        $rows = collect($this->actingAs($this->admin, 'api')->getJson('/api/v1/users/students/programme-details?search='.$this->u.'&perPage=50')->assertOk()->json('data.rows'))->keyBy('studentId');
        $this->assertTrue($rows->has($none->id));
        $this->assertTrue($rows->has($gaps->id));
        $this->assertFalse($rows->has($done->id));
        $this->assertContains('choice', $rows[$none->id]['missing']);
        $this->assertContains('admissionSession', $rows[$none->id]['missing']);
        $this->assertSame(['programme', 'entryMode'], $rows[$gaps->id]['missing']);

        // No session given and none on record: that student is reported, the other is filled from their record.
        $res = $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/programme-details/fill', [
            'studentIds' => [$none->id, $gaps->id], 'studyMode' => 'online', 'reason' => 'Migrated without a programme choice',
        ])->assertOk()->json('data');
        $this->assertSame(1, $res['updated']);
        $this->assertSame($none->id, $res['errors'][0]['studentId']);
        $choice = DB::table('admission_program_choices')->where('user_id', $gaps->user_id)->first();
        $this->assertSame($this->program->id, (int) $choice->program_id);
        $this->assertSame('DIRECT_ENTRY', $choice->entry_mode);
        $this->assertSame('online', $choice->study_mode);

        // With a session, the student with nothing gets a choice and an admission session.
        $res = $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/programme-details/fill', [
            'studentIds' => [$none->id], 'studyMode' => 'online', 'sessionId' => $this->session->id, 'reason' => 'Migrated without a programme choice',
        ])->assertOk()->json('data');
        $this->assertSame(1, $res['updated']);
        $this->assertSame($this->session->id, (int) $none->fresh()->entry_session_id);
        $this->assertTrue(DB::table('admission_program_choices')->where('user_id', $none->user_id)->where('session_id', $this->session->id)->where('program_id', $this->program->id)->exists());

        $this->actingAs($this->user('st2'.$this->u, 'student'), 'api')->getJson('/api/v1/users/students/programme-details')->assertForbidden();
    }

    public function test_only_a_super_admin_changes_moodles_login_page(): void
    {
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('hasFunction')->andReturnTrue();
            $m->shouldReceive('callPlugin')->with('local_qverseportal_get_login_settings', [])->andReturn(['alternateloginurl' => '', 'portalsigninurl' => 'https://portal.test/auth/signin', 'wwwroot' => 'https://lms.test']);
            $m->shouldReceive('callPlugin')->with('local_qverseportal_set_login_settings', \Mockery::on(fn ($p) => $p['alternateloginurl'] === ''))->once()->andReturn([]);
        });
        config(['moodle.base_url' => 'https://lms.test']);

        $this->actingAs($this->admin, 'api')->getJson('/api/v1/moodle-sync/login-page')->assertForbidden();
        $sa = $this->user('sa'.$this->u, 'super_admin');
        $this->actingAs($sa, 'api')->getJson('/api/v1/moodle-sync/login-page')->assertOk()
            ->assertJsonPath('data.pluginAvailable', true)->assertJsonPath('data.bypassUrl', 'https://lms.test/login/index.php?noredirect=1');
        $this->actingAs($sa, 'api')->putJson('/api/v1/moodle-sync/login-page', ['alternateLoginUrl' => null])->assertOk();
        $this->actingAs($sa, 'api')->putJson('/api/v1/moodle-sync/login-page', ['alternateLoginUrl' => 'not a url'])->assertUnprocessable();
    }
}
