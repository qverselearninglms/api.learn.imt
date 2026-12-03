<?php

namespace Tests\Feature;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Lecturer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-19: semester rollover readiness on an "All programmes" session,
 * the bell badge counting only in-app notifications, single sign-out to the
 * LMS, and tutors' assigned courses on the admin list.
 */
class AdminFixesNovember19Test extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'nf' . substr(md5(uniqid('', true)), 0, 8);
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    public function test_rollover_readiness_answers_for_a_session_with_no_major_program(): void
    {
        $sa = $this->user("sa{$this->u}", 'super_admin');
        $session = AcademicSession::query()->create(['name' => substr("S{$this->u}", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => false, 'major_program_id' => null]);
        $semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First Semester', 'start_date' => now(), 'end_date' => now()->addMonths(4), 'is_active' => false]);

        $this->actingAs($sa, 'api')->getJson("/api/v1/semesters/{$semester->id}/rollover-readiness")->assertOk();
    }

    public function test_the_unread_badge_counts_only_in_app_notifications(): void
    {
        $admin = $this->user("ad{$this->u}", 'admin');
        foreach (['IN_APP', 'IN_APP', 'EMAIL'] as $channel) {
            DB::table('notifications')->insert(['user_id' => $admin->id, 'subject' => 's', 'body' => 'b', 'channel' => $channel, 'status' => 'SENT', 'created_at' => now()]);
        }

        $count = fn () => $this->actingAs($admin, 'api')->getJson('/api/v1/notifications/unread-count')->assertOk()->json();
        $this->assertStringContainsString('2', json_encode($count()));

        DB::table('notifications')->where('user_id', $admin->id)->where('channel', 'IN_APP')->update(['status' => 'READ', 'read_at' => now()]);
        $this->assertStringContainsString('0', json_encode($count()));
    }

    public function test_logout_sends_someone_with_an_lms_account_through_the_lms_logout(): void
    {
        config(['moodle.base_url' => 'https://lms.example.test/']);
        $student = $this->user("st{$this->u}", 'student');

        $this->actingAs($student, 'api')->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('lmsLogoutUrl', null);

        MoodleSyncUser::query()->forceCreate(['user_id' => $student->id, 'moodle_user_id' => 991, 'moodle_username' => "st{$this->u}", 'moodle_role' => 'student', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $url = $this->actingAs($student, 'api')->postJson('/api/v1/auth/logout')->assertOk()->json('lmsLogoutUrl');
        // A Moodle-local return (PARAM_LOCALURL); an outside address would be emptied.
        $this->assertSame('https://lms.example.test/auth/userkey/logout.php?return=%2Flogin%2Findex.php', $url);
    }

    public function test_the_tutor_list_shows_assigned_courses(): void
    {
        $sa = $this->user("sb{$this->u}", 'super_admin');
        $tutorUser = $this->user("tu{$this->u}", 'tutor');
        $lecturer = Lecturer::query()->forceCreate(['user_id' => $tutorUser->id, 'staff_number' => "ST{$this->u}", 'designation' => 'Lecturer I']);
        $session = AcademicSession::query()->create(['name' => substr("T{$this->u}", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => false]);
        $semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First Semester', 'start_date' => now(), 'end_date' => now()->addMonths(4), 'is_active' => false]);
        $course = DB::table('courses')->insertGetId(['code' => substr("C{$this->u}", 0, 10), 'title' => 'Intro to Testing', 'credit_units' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $offering = DB::table('course_offerings')->insertGetId(['course_id' => $course, 'semester_id' => $semester->id, 'academic_session_id' => $session->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('course_offering_lecturers')->insert(['offering_id' => $offering, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);

        $rows = $this->actingAs($sa, 'api')->getJson('/api/v1/users/lecturers?search=' . $this->u . '&limit=50')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $lecturer->id);
        $this->assertNotNull($row);
        $this->assertSame('Intro to Testing', $row['assignedCourses'][0]['courseTitle']);
    }
}
