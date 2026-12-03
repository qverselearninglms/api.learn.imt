<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Auth\Mail\PasswordResetLinkMail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 2026-12-03: "forgot password" emails a reset link (it used to make the token and send nothing). */
class PasswordResetEmailTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_reset_link_is_emailed_whatever_the_case_of_the_address(): void
    {
        Mail::fake();
        $u = 'pr'.substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Stan', 'last_name' => 'Ley', 'password_hash' => bcrypt('x')]);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => strtoupper($u).'@TEST.LOCAL'])->assertOk();

        Mail::assertSent(PasswordResetLinkMail::class, function (PasswordResetLinkMail $m) use ($user) {
            return $m->hasTo($user->email) && str_contains($m->url, '/auth/reset-password?token=')
                && str_contains($m->url, (string) \App\Models\Auth\PasswordReset::query()->where('user_id', $user->id)->latest('id')->value('token'));
        });
    }

    public function test_an_unknown_address_gets_the_same_answer_and_no_email(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody-'.uniqid().'@test.local'])->assertOk();
        Mail::assertNothingSent();
    }
}
