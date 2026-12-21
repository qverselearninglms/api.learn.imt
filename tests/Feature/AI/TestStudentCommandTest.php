<?php

namespace Tests\Feature\AI;

use App\Models\Payment\FeeType;
use App\Models\User\Student;
use Illuminate\Support\Facades\DB;

/** qhub:test-student (2026-12-10): login works, every active offering enrolled, fees waived not paid, real students untouched, --remove switches it off. */
final class TestStudentCommandTest extends AiFeatureTestCase
{
    public function test_creates_a_ready_student_then_removes_it(): void
    {
        $session = DB::table('course_offerings')->where('id', $this->offering)->value('academic_session_id');
        DB::table('academic_sessions')->where('id', $session)->update(['is_active' => true]);
        $program = DB::table('programs')->where('id', Student::query()->where('user_id', $this->student->id)->value('program_id'))->first();
        FeeType::query()->create(['name' => "Tuition {$this->u}", 'category' => 'TUITION', 'amount' => 1000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $session]);

        $email = "tester{$this->u}@example.com";
        putenv('TEST_STUDENT_PW=Secret-pass-123');
        $this->artisan('qhub:test-student', ['email' => $email, '--programme' => $program->code, '--password-env' => 'TEST_STUDENT_PW'])
            ->expectsOutputToContain('Test student created.')->assertSuccessful();

        $userId = DB::table('users')->where('email', $email)->value('id');
        $student = Student::query()->where('user_id', $userId)->firstOrFail();
        $this->assertStringStartsWith('TEST/', $student->matric_number);
        $this->assertTrue(DB::table('student_enrollments')->where('student_id', $student->id)->where('offering_id', $this->offering)->where('status', 'ENROLLED')->exists());
        $this->assertSame(0, DB::table('invoices')->where('user_id', $userId)->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])->count());
        $this->assertGreaterThan(0, DB::table('invoices')->where('user_id', $userId)->where('status', 'WAIVED')->count());
        $this->assertSame(0, DB::table('invoices')->where('user_id', $userId)->where('status', 'PAID')->count());

        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $email, 'password' => 'Secret-pass-123'])->assertOk();
        $this->assertTrue(app(\App\Modules\User\Services\StudentProfileService::class)->check($student)['complete'], 'profile gate would block the student');

        // Re-running repairs, keeps the password.
        $this->artisan('qhub:test-student', ['email' => $email])->expectsOutputToContain('Test student repaired.')->assertSuccessful();

        // A real student's email is refused.
        $this->artisan('qhub:test-student', ['email' => $this->student->email])->assertFailed();
        $this->artisan('qhub:test-student', ['email' => $this->student->email, '--remove' => true])->assertFailed();
        $this->assertTrue(DB::table('users')->where('id', $this->student->id)->exists());

        $this->artisan('qhub:test-student', ['email' => $email, '--remove' => true])->assertSuccessful();
        $this->assertFalse((bool) DB::table('users')->where('id', $userId)->value('is_active'));
        $this->assertSame('WITHDRAWN', DB::table('students')->where('id', $student->id)->value('status'));
        $this->assertSame(0, DB::table('student_enrollments')->where('student_id', $student->id)->count());
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $email, 'password' => 'Secret-pass-123'])->assertForbidden();

        // Running it again turns it back on.
        $this->artisan('qhub:test-student', ['email' => $email])->assertSuccessful();
        $this->assertTrue((bool) DB::table('users')->where('id', $userId)->value('is_active'));
        $this->assertSame('ACTIVE', DB::table('students')->where('id', $student->id)->value('status'));
        putenv('TEST_STUDENT_PW');
    }

    public function test_one_account_can_be_student_tutor_and_admin(): void
    {
        $session = DB::table('course_offerings')->where('id', $this->offering)->value('academic_session_id');
        DB::table('academic_sessions')->where('id', $session)->update(['is_active' => true]);
        $program = DB::table('programs')->where('id', Student::query()->where('user_id', $this->student->id)->value('program_id'))->first();
        $email = "multi{$this->u}@example.com";
        putenv('TEST_STUDENT_PW=Secret-pass-123');
        $this->artisan('qhub:test-student', ['email' => $email, '--programme' => $program->code, '--password-env' => 'TEST_STUDENT_PW', '--roles' => 'student,tutor,admin', '--tutor-courses' => $this->courseCode])
            ->expectsOutputToContain('Tutor of:   '.$this->courseCode)->assertSuccessful();
        $user = \App\Models\User::query()->where('email', $email)->firstOrFail();

        $login = $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $email, 'password' => 'Secret-pass-123'])->assertOk();
        $this->assertEqualsCanonicalizing(['student', 'tutor', 'admin'], $login->json('user.roles'));

        // As a tutor it reaches the course it teaches (it is also enrolled there as a student; either right is enough).
        $this->assertTrue(app(\App\Modules\AI\Services\AiCourseAccess::class)->allows($user, $this->offering));
        $lecturer = DB::table('lecturers')->where('user_id', $user->id)->value('id');
        $this->assertTrue(DB::table('course_offering_lecturers')->where('lecturer_id', $lecturer)->where('offering_id', $this->offering)->exists());
        DB::table('student_enrollments')->where('student_id', Student::query()->where('user_id', $user->id)->value('id'))->delete();
        $this->assertTrue(app(\App\Modules\AI\Services\AiCourseAccess::class)->allows($user, $this->offering), 'tutor right alone is enough');

        // "For you" follows the role the user switched into, and ignores a role they do not hold.
        $this->actingAs($user, 'api')->getJson('/api/v1/insights/me', ['X-Active-Role' => 'TUTOR'])->assertOk()->assertJsonPath('data.role', 'tutor');
        $this->actingAs($user, 'api')->getJson('/api/v1/insights/me', ['X-Active-Role' => 'student'])->assertJsonPath('data.role', 'student');
        $this->actingAs($user, 'api')->getJson('/api/v1/insights/me', ['X-Active-Role' => 'super_admin'])->assertJsonPath('data.role', 'admin');

        // Re-running without tutor takes the tutor role and classes away; --remove takes every extra role.
        $this->artisan('qhub:test-student', ['email' => $email, '--roles' => 'student,admin'])->assertSuccessful();
        $this->assertFalse(DB::table('course_offering_lecturers')->where('lecturer_id', $lecturer)->exists());
        $this->assertEqualsCanonicalizing(['student', 'admin'], $user->fresh()->roles->pluck('name')->all());
        $this->artisan('qhub:test-student', ['email' => $email, '--remove' => true])->assertSuccessful();
        $this->assertSame(['student'], $user->fresh()->roles->pluck('name')->all());
        $this->artisan('qhub:test-student', ['email' => $email, '--roles' => 'student,wizard'])->assertFailed();
        putenv('TEST_STUDENT_PW');
    }
}
