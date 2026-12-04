<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Support\SystemAccount;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The account scheduled Moodle jobs act as comes from SYSTEM_ACCOUNT_EMAIL,
 * not a hard-coded email that only exists on one deployment.
 */
class SystemAccountTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $prefix, ?string $role = null): User
    {
        $u = $prefix . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'T', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user;
    }

    private function oldestSuperAdmin(): ?int
    {
        return User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->value('id');
    }

    public function test_configured_email_is_used_case_insensitively(): void
    {
        $this->makeUser('sa', 'super_admin');
        $account = $this->makeUser('sys');
        config(['app.system_account_email' => '  ' . strtoupper($account->email) . ' ']);

        $this->assertSame($account->id, SystemAccount::resolve()?->id);
    }

    public function test_falls_back_to_the_oldest_super_admin_when_unset_or_unknown(): void
    {
        $this->makeUser('sa', 'super_admin');
        $expected = $this->oldestSuperAdmin();
        $this->assertNotNull($expected);

        config(['app.system_account_email' => null]);
        $this->assertSame($expected, SystemAccount::resolve()?->id);

        config(['app.system_account_email' => 'nobody-' . uniqid() . '@test.local']);
        $this->assertSame($expected, SystemAccount::resolve()?->id);
    }
}
