<?php

namespace Tests\Feature\Audit;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Student problems (2026-11-19): recorded, escalated, resolved. */
class UserProblemTest extends TestCase
{
    use DatabaseTransactions;

    private function person(string $role): User
    {
        $u = $role . substr(md5(uniqid('', true)), 0, 6);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('Secret-123')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    public function test_a_learners_failure_is_recorded_once_and_staff_failures_are_not(): void
    {
        $applicant = $this->person('applicant');
        $before = DB::table('user_problem_events')->count();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $applicant->email, 'password' => 'Wrong-password-1'])->assertStatus(401);
        }
        $row = DB::table('user_problem_events')->where('user_id', $applicant->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('Signing in', $row->action);
        $this->assertSame(3, (int) $row->occurrences);
        $this->assertSame('applicant', $row->role);

        $admin = $this->person('admin');
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $admin->email, 'password' => 'Wrong-password-1']);
        $this->assertSame($before + 1, DB::table('user_problem_events')->count(), 'Staff sign-in failures are not student problems.');
    }

    public function test_an_admin_escalates_and_only_a_super_admin_closes_it(): void
    {
        $student = $this->person('student');
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $student->username, 'password' => 'Wrong-password-1']);
        $id = (int) DB::table('user_problem_events')->where('user_id', $student->id)->value('id');

        $admin = $this->person('admin');
        $super = $this->person('super_admin');
        $this->actingAs($admin, 'api')->getJson('/api/v1/audit/problems?state=OPEN')->assertOk()->assertJsonFragment(['id' => $id]);
        $this->actingAs($admin, 'api')->postJson("/api/v1/audit/problems/$id/escalate", ['note' => 'Cannot sign in, please reset'])->assertOk();
        $this->assertSame('ESCALATED', DB::table('user_problem_events')->where('id', $id)->value('state'));
        $this->assertTrue(DB::table('notifications')->where('user_id', $super->id)->where('subject', 'like', 'Escalated:%')->exists());

        $this->actingAs($admin, 'api')->postJson("/api/v1/audit/problems/$id/resolve")->assertForbidden();
        $this->actingAs($super, 'api')->postJson("/api/v1/audit/problems/$id/resolve", ['note' => 'Password reset'])->assertOk();
        $this->assertSame('RESOLVED', DB::table('user_problem_events')->where('id', $id)->value('state'));

        $this->actingAs($student, 'api')->getJson('/api/v1/audit/problems')->assertForbidden();
    }
}
