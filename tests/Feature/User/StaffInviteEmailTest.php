<?php

namespace Tests\Feature\User;

use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Notification\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * 2026-11-03: staff invites failed with "No welcome email template
 * configured" because nothing ever created the `tutor_welcome_email`
 * template that UserModuleService::sendOnboardingEmail() looks up.
 * Migration 2026_11_03_000001_seed_tutor_welcome_email_template now
 * creates it; these tests pin that create + resend-invite actually deliver.
 */
class StaffInviteEmailTest extends TestCase
{
    use DatabaseTransactions;

    private int $seq = 0;

    private function uniq(): string
    {
        return 'SINV' . substr(md5(uniqid('', true)), 0, 8) . (++$this->seq);
    }

    private function admin(): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    private function createStaff(User $admin, string $email): \Illuminate\Testing\TestResponse
    {
        $u = $this->uniq();
        $majorProgram = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);

        return $this->actingAs($admin, 'api')->postJson('/api/v1/users/staff', [
            'email' => $email,
            'firstName' => 'Ada',
            'lastName' => 'Obi',
            'staffNumber' => "ST$u",
            'designation' => 'Officer',
            'jobTitle' => 'Admin Officer',
            'majorProgramId' => $majorProgram->id,
        ]);
    }

    public function test_welcome_template_is_seeded_by_migration(): void
    {
        $this->assertDatabaseHas('notification_templates', [
            'name' => 'tutor_welcome_email',
            'channel' => 'EMAIL',
            'is_active' => true,
        ]);
    }

    public function test_creating_staff_sends_the_welcome_email(): void
    {
        Mail::fake();
        $email = $this->uniq() . '@test.local';

        $resp = $this->createStaff($this->admin(), $email)->assertCreated();

        $resp->assertJsonPath('userCreated', true);
        $resp->assertJsonPath('emailSent', true);
        $resp->assertJsonMissingPath('emailError');
        $resp->assertJsonMissingPath('generatedPassword');

        $user = User::query()->where('email', $email)->firstOrFail();
        $notification = Notification::query()->where('user_id', $user->id)->latest('id')->firstOrFail();

        self::assertSame('SENT', $notification->status);
        self::assertSame('EMAIL', $notification->channel);
        self::assertStringContainsString('Ada', $notification->body);
        self::assertStringContainsString($email, $notification->body);
        self::assertStringNotContainsString('{{', $notification->body, 'Every template placeholder should be filled in.');
        self::assertStringContainsString(rtrim((string) config('app.frontend_url'), '/') . '/auth/signin', $notification->body);
        self::assertStringNotContainsString('/login', $notification->body);
        self::assertStringNotContainsString('Temporary password', $notification->body);
        self::assertStringNotContainsString('—', $notification->body);
    }

    /** 2026-11-12: invite link -> set password -> sign in with email + that password. */
    public function test_invitation_link_sets_the_password_then_the_person_signs_in(): void
    {
        Mail::fake();
        $email = $this->uniq() . '@test.local';
        $this->createStaff($this->admin(), $email)->assertCreated();

        $user = User::query()->where('email', $email)->firstOrFail();
        $body = Notification::query()->where('user_id', $user->id)->latest('id')->value('body');
        self::assertMatchesRegularExpression('#/auth/set-password\?token=([0-9a-f-]{36})#', $body);
        preg_match('#/auth/set-password\?token=([0-9a-f-]{36})#', $body, $m);

        $this->postJson('/api/v1/auth/reset-password', ['token' => $m[1], 'newPassword' => 'My-Own-Pass-1'])
            ->assertOk()->assertJsonPath('email', $email);

        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $email, 'password' => 'My-Own-Pass-1'])
            ->assertOk()->assertJsonPath('mustResetPassword', false);

        // Single use.
        $this->postJson('/api/v1/auth/reset-password', ['token' => $m[1], 'newPassword' => 'Another-Pass-2'])->assertStatus(400);
    }

    /** 2026-11-12: an Instance Reset emptied notification_templates and every invite failed. */
    public function test_invite_still_sends_when_the_template_was_deleted(): void
    {
        Mail::fake();
        \Illuminate\Support\Facades\DB::table('notifications')->whereIn('template_id', \Illuminate\Support\Facades\DB::table('notification_templates')->where('name', 'tutor_welcome_email')->select('id'))->update(['template_id' => null]);
        \Illuminate\Support\Facades\DB::table('notification_templates')->where('name', 'tutor_welcome_email')->delete();

        $this->createStaff($this->admin(), $this->uniq() . '@test.local')
            ->assertCreated()
            ->assertJsonPath('emailSent', true)
            ->assertJsonMissingPath('emailError');

        $this->assertDatabaseHas('notification_templates', ['name' => 'tutor_welcome_email', 'is_active' => true]);
    }

    public function test_resend_invite_sends_the_welcome_email(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $staffId = $this->createStaff($admin, $this->uniq() . '@test.local')->assertCreated()->json('data.id');

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/users/staff/{$staffId}/resend-invite")
            ->assertCreated()
            ->assertJsonPath('data.emailSent', true)
            ->assertJsonMissingPath('data.emailError');
    }
}
