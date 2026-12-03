<?php

namespace Tests\Feature\Academic;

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
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-24: a new student starts in the session they were admitted into,
 * first semester, even while the previous session is still active in its
 * second semester. They were shown 100-level second-semester courses.
 */
class NewStudentEntryTermTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Program $program;

    private AcademicSession $current;

    private AcademicSession $next;

    private Semester $currentSecond;

    private Semester $nextFirst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'ne'.substr(md5(uniqid('', true)), 0, 8);

        AcademicSession::query()->update(['is_active' => false]);
        Semester::query()->update(['is_active' => false]);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);

        // 2025/2026 is active and in its second semester; 2026/2027 (the open admission cycle) hasn't started.
        $this->current = AcademicSession::query()->create(['name' => substr("C$u", 0, 20), 'start_date' => now()->subMonths(8), 'end_date' => now()->addMonths(3), 'is_active' => true, 'major_program_id' => $mp->id]);
        Semester::query()->create(['academic_session_id' => $this->current->id, 'name' => 'First', 'start_date' => now()->subMonths(8), 'end_date' => now()->subMonths(3), 'is_active' => false]);
        $this->currentSecond = Semester::query()->create(['academic_session_id' => $this->current->id, 'name' => 'Second', 'start_date' => now()->subMonths(2), 'end_date' => now()->addMonths(3), 'is_active' => true]);

        $this->next = AcademicSession::query()->create(['name' => substr("N$u", 0, 20), 'start_date' => now()->addMonths(4), 'end_date' => now()->addMonths(16), 'is_active' => false, 'major_program_id' => $mp->id]);
        // Created second-semester first, so "lowest id" alone would pick the wrong one.
        Semester::query()->create(['academic_session_id' => $this->next->id, 'name' => 'Second', 'start_date' => now()->addMonths(10), 'end_date' => now()->addMonths(16)]);
        $this->nextFirst = Semester::query()->create(['academic_session_id' => $this->next->id, 'name' => 'First', 'start_date' => now()->addMonths(4), 'end_date' => now()->addMonths(9)]);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);
    }

    /** A student admitted into $session (admissions.session_id). */
    private function student(AcademicSession $session, string $tag): User
    {
        $u = $this->u.$tag;
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'S', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        $appId = (int) DB::table('admission_applications')->insertGetId([
            'user_id' => $user->id, 'application_number' => "A$u", 'session_id' => $session->id, 'program_id' => $this->program->id,
            'entry_mode' => 'UTME', 'first_name' => 'S', 'last_name' => $u, 'email' => "$u@test.local", 'phone_number' => '08000000000',
            'date_of_birth' => '2005-01-01', 'gender' => 'MALE', 'state_of_origin' => 'Enugu', 'lga_of_origin' => 'Nsukka', 'religion' => 'Christianity',
            'hometown' => 'Nsukka', 'hometown_address' => 'Somewhere long enough', 'contact_address' => 'Somewhere long enough',
            'next_of_kin_name' => 'K', 'next_of_kin_relationship' => 'Parent', 'next_of_kin_phone_number' => '08000000000', 'next_of_kin_address' => 'Somewhere',
            'start_term' => 'First', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admissionId = (int) DB::table('admissions')->insertGetId([
            'application_id' => $appId, 'matric_number' => "MA$u", 'admission_number' => "AD$u", 'program_id' => $this->program->id,
            'level_id' => DB::table('levels')->value('id'), 'session_id' => $session->id, 'admission_date' => now(), 'admission_type' => 'UTME',
            'status' => 'ACCEPTED', 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Student::query()->create(['user_id' => $user->id, 'admission_id' => $admissionId, 'matric_number' => "M$u", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE']);

        return $user;
    }

    private function offering(Semester $semester, string $code): CourseOffering
    {
        $course = Course::query()->create(['code' => substr($code.substr($this->u, 2), 0, 15), 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL']);
        ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => true]);

        return CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $semester->academic_session_id, 'semester_id' => $semester->id, 'status' => 'OPEN']);
    }

    public function test_a_new_student_starts_in_the_admission_sessions_first_semester(): void
    {
        $user = $this->student($this->next, 'n');
        $terms = app(ActiveTermResolver::class);

        $this->assertSame($this->next->id, $terms->sessionForUser($user)?->id);
        $this->assertSame($this->nextFirst->id, $terms->semesterForUser($user)?->id);

        // The course list only offers the admission session's first-semester courses.
        $wrong = $this->offering($this->currentSecond, 'ECO182');
        $right = $this->offering($this->nextFirst, 'ECO101');
        $ids = collect($this->actingAs($user, 'api')->getJson('/api/v1/courses/offerings')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($right->id, $ids);
        $this->assertNotContains($wrong->id, $ids);

        $this->actingAs($user, 'api')->getJson('/api/v1/academic-calendar')->assertOk()
            ->assertJsonPath('session.id', $this->next->id)->assertJsonPath('currentSemester.id', $this->nextFirst->id);
    }

    public function test_an_existing_student_keeps_the_active_term(): void
    {
        $user = $this->student($this->current, 'o');
        // Already registered in their session, so the active semester applies.
        $first = Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'First')->first();
        $student = Student::query()->where('user_id', $user->id)->first();
        DB::table('student_enrollments')->insert(['student_id' => $student->id, 'offering_id' => $this->offering($first, 'ECO101')->id, 'semester_id' => $first->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);

        $this->assertSame($this->currentSecond->id, app(ActiveTermResolver::class)->semesterForUser($user)?->id);
    }

    public function test_a_late_student_in_the_active_session_still_starts_in_the_first_semester(): void
    {
        $user = $this->student($this->current, 'l');
        $first = Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'First')->first();

        $this->assertSame($first->id, app(ActiveTermResolver::class)->semesterForUser($user)?->id);
    }

    public function test_the_cleanup_command_lists_then_drops_registrations_outside_the_admission_session(): void
    {
        $user = $this->student($this->next, 'c');
        $student = Student::query()->where('user_id', $user->id)->first();
        $wrong = $this->offering($this->currentSecond, 'ECO182');
        $enrollmentId = (int) DB::table('student_enrollments')->insertGetId(['student_id' => $student->id, 'offering_id' => $wrong->id, 'semester_id' => $this->currentSecond->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);

        $this->artisan('students:entry-term-registrations')->assertSuccessful();
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('id', $enrollmentId)->value('status'), 'listing changes nothing');

        $this->artisan('students:entry-term-registrations', ['--apply' => true])->assertSuccessful();
        $this->assertSame('DROPPED', DB::table('student_enrollments')->where('id', $enrollmentId)->value('status'));
    }

    /** An admin; $majorProgramId set = scoped to that major program only. */
    private function admin(string $tag, ?int $majorProgramId = null): User
    {
        $u = $this->u.$tag;
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'A', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id'), 'major_program_id' => $majorProgramId]);

        return $user->fresh();
    }

    /** A new student registered for $count wrong (current second-semester) courses. @return array{0: Student, 1: list<int>} */
    private function wronglyRegistered(string $tag, int $count = 2): array
    {
        $student = Student::query()->where('user_id', $this->student($this->next, $tag)->id)->first();
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = (int) DB::table('student_enrollments')->insertGetId(['student_id' => $student->id, 'offering_id' => $this->offering($this->currentSecond, "W$tag$i")->id, 'semester_id' => $this->currentSecond->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
        }

        return [$student, $ids];
    }

    public function test_an_admin_lists_new_students_with_wrong_registrations_and_drops_one(): void
    {
        [$student, [$first, $second]] = $this->wronglyRegistered('a');
        $admin = $this->admin('adm');

        $row = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term?search='.$student->matric_number)->assertOk()->json('data'))->firstWhere('studentId', $student->id);
        $this->assertNotNull($row, 'the student is listed');
        $this->assertContains('WRONG_TERM_REGISTRATIONS', $row['issues']);
        $this->assertSame([$first, $second], array_column($row['wrongRegistrations'], 'enrollmentId'));
        $this->assertSame($this->nextFirst->id, $row['term']['semester']['id']);

        $this->actingAs($admin, 'api')->postJson("/api/v1/enrollments/entry-term/students/{$student->id}/drop", ['enrollmentIds' => [$first]])
            ->assertOk()->assertJsonPath('data.droppedEnrollmentIds', [$first])
            ->assertJsonCount(1, 'data.student.wrongRegistrations');
        $this->assertSame('DROPPED', DB::table('student_enrollments')->where('id', $first)->value('status'));
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('id', $second)->value('status'));
        $this->assertTrue(DB::table('audit_logs')->where('entity_type', 'StudentEnrollment')->where('entity_id', $first)->where('user_id', $admin->id)->exists());
    }

    public function test_only_wrong_registrations_can_be_dropped_here(): void
    {
        [$student] = $this->wronglyRegistered('r', 1);
        $right = (int) DB::table('student_enrollments')->insertGetId(['student_id' => $student->id, 'offering_id' => $this->offering($this->nextFirst, 'RIGHT1')->id, 'semester_id' => $this->nextFirst->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);

        $this->actingAs($this->admin('adm'), 'api')->postJson("/api/v1/enrollments/entry-term/students/{$student->id}/drop", ['enrollmentIds' => [$right]])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_A_WRONG_REGISTRATION');
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('id', $right)->value('status'));
    }

    /** 2026-12-02: a withdrawn student is never listed or dropped here; a search says why. */
    public function test_a_withdrawn_student_is_left_out(): void
    {
        [$student, $ids] = $this->wronglyRegistered('wd', 1);
        $student->update(['status' => 'WITHDRAWN']);
        $admin = $this->admin('adm');

        $listed = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term')->assertOk()->json('data'))->pluck('studentId');
        $this->assertNotContains($student->id, $listed->all());

        $row = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term?search='.$student->matric_number)->assertOk()->json('data'))->firstWhere('studentId', $student->id);
        $this->assertSame([], $row['issues']);
        $this->assertStringContainsString('withdrawn', $row['note']);

        $this->actingAs($admin, 'api')->postJson('/api/v1/enrollments/entry-term/drop-all', ['majorProgramId' => $this->program->major_program_id])->assertOk();
        $this->assertSame('ENROLLED', DB::table('student_enrollments')->where('id', $ids[0])->value('status'));
    }

    public function test_drop_all_clears_every_listed_student(): void
    {
        [, $a] = $this->wronglyRegistered('x', 1);
        [, $b] = $this->wronglyRegistered('y', 2);

        $this->actingAs($this->admin('adm'), 'api')->postJson('/api/v1/enrollments/entry-term/drop-all', ['majorProgramId' => $this->program->major_program_id])
            ->assertOk()->assertJsonPath('data.droppedRegistrations', 3)->assertJsonPath('data.students', 2);
        $this->assertSame(['DROPPED'], DB::table('student_enrollments')->whereIn('id', array_merge($a, $b))->distinct()->pluck('status')->all());
    }

    public function test_an_admin_corrects_the_level(): void
    {
        $levels = DB::table('levels')->orderBy('numeric_value')->limit(2)->pluck('id')->all();
        $this->assertCount(2, $levels, 'two seeded levels');
        $student = Student::query()->where('user_id', $this->student($this->next, 'v')->id)->first();
        DB::table('admissions')->where('id', $student->admission_id)->update(['level_id' => $levels[0]]);
        $student->update(['current_level_id' => $levels[1]]);
        $admin = $this->admin('adm');

        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments/entry-term/students/{$student->id}")->assertOk()
            ->assertJsonPath('data.expectedLevel.id', $levels[0])->assertJsonPath('data.issues', ['LEVEL_MISMATCH']);
        $this->actingAs($admin, 'api')->patchJson("/api/v1/enrollments/entry-term/students/{$student->id}/level", ['levelId' => $levels[0]])
            ->assertOk()->assertJsonPath('data.currentLevel.id', $levels[0])->assertJsonPath('data.issues', []);
    }

    /** 2026-12-02: a direct entry student admitted at Level 100 belongs at the direct entry level. */
    public function test_a_direct_entry_student_is_expected_at_the_direct_entry_level(): void
    {
        $l100 = (int) DB::table('levels')->where('numeric_value', 100)->value('id');
        $l200 = (int) DB::table('levels')->where('numeric_value', 200)->value('id');
        $this->assertGreaterThan(0, $l100 * $l200, 'levels 100 and 200 seeded');
        $this->program->update(['direct_entry_level_id' => $l200]);
        $student = Student::query()->where('user_id', $this->student($this->next, 'de')->id)->first();
        DB::table('admissions')->where('id', $student->admission_id)->update(['level_id' => $l100]);
        $student->update(['entry_mode' => 'DIRECT_ENTRY', 'current_level_id' => $l200, 'entry_level_id' => $l200]);
        $admin = $this->admin('dea');

        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments/entry-term/students/{$student->id}")->assertOk()
            ->assertJsonPath('data.expectedLevel.id', $l200)->assertJsonPath('data.issues', []);

        // A UTME student admitted at Level 100 is still expected there.
        $student->update(['entry_mode' => 'UTME']);
        $this->actingAs($admin, 'api')->getJson("/api/v1/enrollments/entry-term/students/{$student->id}")->assertOk()
            ->assertJsonPath('data.expectedLevel.id', $l100)->assertJsonPath('data.issues', ['LEVEL_MISMATCH']);
    }

    public function test_students_and_out_of_scope_admins_are_refused(): void
    {
        [$student] = $this->wronglyRegistered('s', 1);
        $this->actingAs(User::query()->findOrFail($student->user_id), 'api')->getJson('/api/v1/enrollments/entry-term')->assertForbidden();

        $otherMp = MajorProgram::query()->create(['code' => "O{$this->u}", 'name' => "Other {$this->u}"]);
        $scoped = $this->admin('sc', $otherMp->id);
        $this->actingAs($scoped, 'api')->getJson("/api/v1/enrollments/entry-term/students/{$student->id}")->assertForbidden();
        $this->assertNotContains($student->id, array_column($this->actingAs($scoped, 'api')->getJson('/api/v1/enrollments/entry-term')->assertOk()->json('data'), 'studentId'));
    }

    public function test_an_existing_student_is_not_a_new_student(): void
    {
        $student = Student::query()->where('user_id', $this->student($this->current, 'e')->id)->first();
        $older = AcademicSession::query()->create(['name' => substr("O{$this->u}", 0, 20), 'start_date' => now()->subMonths(20), 'end_date' => now()->subMonths(9), 'is_active' => false, 'major_program_id' => $this->program->major_program_id]);
        DB::table('admissions')->where('id', $student->admission_id)->update(['session_id' => $older->id]);

        $this->actingAs($this->admin('adm'), 'api')->getJson("/api/v1/enrollments/entry-term/students/{$student->id}")
            ->assertStatus(422)->assertJsonPath('code', 'NOT_A_NEW_STUDENT');
    }

    public function test_the_registration_page_offers_a_new_student_the_admission_sessions_first_semester(): void
    {
        $user = $this->student($this->next, 'g');
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);

        $this->actingAs($user->fresh(), 'api')->getJson('/api/v1/me/registration-context')
            ->assertOk()->assertJsonPath('data.semester.id', $this->nextFirst->id);
    }

    public function test_a_search_shows_any_student_and_why_they_are_not_new(): void
    {
        $user = $this->student($this->current, 'k');
        $student = Student::query()->where('user_id', $user->id)->first();
        DB::table('student_enrollments')->insert(['student_id' => $student->id, 'offering_id' => $this->offering(Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'First')->first(), 'OLD102')->id, 'semester_id' => Semester::query()->where('academic_session_id', $this->current->id)->where('name', 'First')->value('id'), 'status' => 'ENROLLED', 'enrolled_at' => now()]);
        $older = AcademicSession::query()->create(['name' => substr("Q{$this->u}", 0, 20), 'start_date' => now()->subMonths(20), 'end_date' => now()->subMonths(9), 'is_active' => false, 'major_program_id' => $this->program->major_program_id]);
        DB::table('admissions')->where('id', $student->admission_id)->update(['session_id' => $older->id]);
        $newcomer = Student::query()->where('user_id', $this->student($this->next, 'h')->id)->first();
        $admin = $this->admin('adm');

        $returning = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term?search='.$student->matric_number)->assertOk()->json('data'))->firstWhere('studentId', $student->id);
        $this->assertNotNull($returning, 'a returning student is shown when searched for');
        $this->assertFalse($returning['isNew']);
        $this->assertStringContainsString('returning student', $returning['note']);
        $this->assertSame($this->currentSecond->id, $returning['term']['semester']['id']);

        // A new student with nothing to fix is shown too, with the term they now get.
        $row = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term?search='.$newcomer->matric_number)->assertOk()->json('data'))->firstWhere('studentId', $newcomer->id);
        $this->assertTrue($row['isNew']);
        $this->assertSame($this->nextFirst->id, $row['term']['semester']['id']);
    }

    public function test_a_missing_admission_link_is_found_through_the_students_own_application(): void
    {
        $user = $this->student($this->next, 'p');
        DB::table('students')->where('user_id', $user->id)->update(['admission_id' => null]);
        $student = Student::query()->where('user_id', $user->id)->first();

        $terms = app(ActiveTermResolver::class);
        $this->assertSame('APPLICATION', $terms->entrySessionSource($student)['source']);
        $this->assertSame($this->nextFirst->id, $terms->semesterForUser($user)?->id);
    }

    public function test_an_admin_corrects_the_admission_session_and_can_undo_it(): void
    {
        $user = $this->student($this->next, 'z');
        $student = Student::query()->where('user_id', $user->id)->first();
        $admissionId = $student->admission_id;
        DB::table('students')->where('id', $student->id)->update(['admission_id' => null]);
        DB::table('admissions')->where('id', $admissionId)->delete();
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $admin = $this->admin('adm');
        $url = "/api/v1/enrollments/entry-term/students/{$student->id}/admission-session";

        // No admission anywhere: not new, and the note says to set it.
        $row = collect($this->actingAs($admin, 'api')->getJson('/api/v1/enrollments/entry-term?search='.$student->matric_number)->json('data'))->firstWhere('studentId', $student->id);
        $this->assertFalse($row['isNew']);
        $this->assertNull($row['admittedInto']);
        $this->assertStringContainsString('Set the session they were admitted into', $row['note']);

        $this->actingAs($admin, 'api')->patchJson($url, ['sessionId' => $this->next->id])->assertOk()
            ->assertJsonPath('data.isNew', true)->assertJsonPath('data.admittedIntoSource', 'OVERRIDE')
            ->assertJsonPath('data.term.semester.id', $this->nextFirst->id);
        $this->assertTrue(DB::table('audit_logs')->where('entity_type', 'Student')->where('entity_id', $student->id)->where('user_id', $admin->id)->exists());
        $this->actingAs($user->fresh(), 'api')->getJson('/api/v1/me/registration-context')
            ->assertOk()->assertJsonPath('data.semester.id', $this->nextFirst->id);

        $this->actingAs($admin, 'api')->patchJson($url, ['sessionId' => null])->assertOk()
            ->assertJsonPath('data.isNew', false)->assertJsonPath('data.admittedInto', null);
    }

    public function test_a_session_of_another_major_programme_is_refused(): void
    {
        $student = Student::query()->where('user_id', $this->student($this->next, 'w')->id)->first();
        $otherMp = MajorProgram::query()->create(['code' => "X{$this->u}", 'name' => "X {$this->u}"]);
        $other = AcademicSession::query()->create(['name' => substr("X{$this->u}", 0, 20), 'start_date' => now()->addMonths(4), 'end_date' => now()->addMonths(16), 'is_active' => false, 'major_program_id' => $otherMp->id]);

        $this->actingAs($this->admin('adm'), 'api')->patchJson("/api/v1/enrollments/entry-term/students/{$student->id}/admission-session", ['sessionId' => $other->id])
            ->assertStatus(422)->assertJsonPath('code', 'SESSION_NOT_FOR_PROGRAMME');
        $this->assertNull(DB::table('students')->where('id', $student->id)->value('entry_session_id'));
    }

    /**
     * End to end (2026-11-25): a new student's own term reaches every student
     * screen — the calendar the frontend now asks, the registration page with
     * their real level and programme (no session standing yet), and exam
     * clearance.
     */
    public function test_a_new_students_term_level_and_programme_reach_every_student_screen(): void
    {
        $user = $this->student($this->next, 'x');
        $student = Student::query()->where('user_id', $user->id)->first();
        $level = DB::table('admissions')->where('id', $student->admission_id)->value('level_id');
        $student->update(['current_level_id' => $level]); // as StudentCreationService::createFromAdmission() does
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $user = $user->fresh();

        // What useMyActiveSession() now reads.
        $this->actingAs($user, 'api')->getJson('/api/v1/academic-calendar')->assertOk()
            ->assertJsonPath('session.id', $this->next->id)->assertJsonPath('currentSemester.id', $this->nextFirst->id);

        // The registration page, with the semester the frontend now sends and without one.
        foreach (['/api/v1/me/registration-context', "/api/v1/me/registration-context?semester_id={$this->nextFirst->id}"] as $url) {
            $this->actingAs($user, 'api')->getJson($url)->assertOk()
                ->assertJsonPath('data.semester.id', $this->nextFirst->id)
                ->assertJsonPath('data.semester.session.id', $this->next->id)
                ->assertJsonPath('data.standing', null)
                ->assertJsonPath('data.student.level.id', (int) $level)
                ->assertJsonPath('data.student.program.id', $this->program->id);
        }

        // Exam clearance is for the same semester.
        $this->assertSame($this->nextFirst->id, app(\App\Modules\ExamClearance\Services\ExamClearanceService::class)->activeSemesterFor($student->fresh())?->id);
    }
}
