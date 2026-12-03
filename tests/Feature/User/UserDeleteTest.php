<?php

namespace Tests\Feature\User;

use App\Models\Auth\Role;
use App\Models\Auth\RefreshToken;
use App\Models\Auth\UserRole;
use App\Models\Result\Grade;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Direct instruction, 2026-09-28: DELETE /users/:id must revoke login
 * (email, username, password, tokens) but destroy nothing else — every
 * other record the user has stays intact, and the original email becomes
 * free for a genuinely new registration.
 */
class UserDeleteTest extends TestCase
{
    use DatabaseTransactions;

    private int $seq = 0;

    private function uniq(): string
    {
        return 'UDEL' . substr(md5(uniqid('', true)), 0, 8) . (++$this->seq);
    }

    private function admin(): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    public function test_delete_revokes_login_but_keeps_every_other_record_and_frees_the_email(): void
    {
        $admin = $this->admin();
        $u = $this->uniq();
        $originalEmail = "$u@test.local";

        $target = User::query()->create(['email' => $originalEmail, 'username' => $u, 'first_name' => 'Kes', 'last_name' => 'Emeka', 'password_hash' => bcrypt('secret123')]);
        UserRole::query()->create(['user_id' => $target->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);

        $faculty = \App\Models\Academic\Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = \App\Models\Academic\Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $program = \App\Models\Academic\Program::query()->create(['department_id' => $dept->id, 'name' => "Prog $u", 'code' => substr($u, 0, 10), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $session = \App\Models\Academic\AcademicSession::query()->create(['name' => "S $u", 'start_date' => '2025-09-01', 'end_date' => '2026-07-31']);
        $semester = \App\Models\Academic\Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => '2025-09-01', 'end_date' => '2026-01-31']);
        $course = \App\Models\Course\Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL']);

        $student = Student::query()->create([
            'user_id' => $target->id, 'matric_number' => "M$u", 'program_id' => $program->id,
            'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE',
        ]);

        $grade = Grade::query()->create([
            'student_id' => $student->id, 'course_id' => $course->id, 'semester_id' => $semester->id,
            'total_score' => 80, 'grade_point' => 5.0, 'status' => 'PUBLISHED',
        ]);

        $refreshToken = RefreshToken::query()->create([
            'user_id' => $target->id, 'token' => hash('sha256', 'plain-token-value-' . $u),
            'expires_at' => now()->addDays(7), 'is_revoked' => false,
        ]);

        $resp = $this->actingAs($admin, 'api')->deleteJson("/api/v1/users/{$target->id}")->assertStatus(204);
        unset($resp);

        $target->refresh();
        self::assertFalse((bool) $target->is_active);
        self::assertNotNull($target->deleted_at);
        self::assertNotSame($originalEmail, $target->email);
        self::assertStringStartsWith('deleted_user_', $target->email);
        self::assertNull($target->password_hash);

        // every other record is untouched — same student, same grade, same name.
        $student->refresh();
        self::assertSame($target->id, $student->user_id);
        self::assertNotNull($student->fresh());
        $grade->refresh();
        self::assertSame((float) 80, (float) $grade->total_score);
        self::assertSame('Kes', $target->first_name);
        self::assertSame('Emeka', $target->last_name);

        // tokens revoked.
        self::assertTrue((bool) $refreshToken->fresh()->is_revoked);

        // the old email can no longer log in.
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $originalEmail, 'password' => 'secret123'])->assertStatus(401);

        // the original email is free for a genuinely new registration.
        $newUser = User::query()->create(['email' => $originalEmail, 'username' => $this->uniq(), 'password_hash' => bcrypt('newpass')]);
        self::assertSame($originalEmail, $newUser->email);

        // deleting an already-deleted account is refused.
        $this->actingAs($admin, 'api')->deleteJson("/api/v1/users/{$target->id}")->assertStatus(409);
    }
}
