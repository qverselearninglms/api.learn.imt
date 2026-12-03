<?php

namespace Tests\Unit;

use App\Models\Auth\Role;
use App\Models\User;
use Tests\TestCase;

class UserAuthorizationTest extends TestCase
{
    public function test_super_admin_is_an_unconditional_role_bypass(): void
    {
        $user = new User();
        $user->setRelation('roles', collect([
            new Role(['name' => 'super_admin']),
        ]));

        $this->assertTrue($user->isSuperAdmin());
        $this->assertTrue($user->hasAnyRole('moodle_sync_operator'));
    }

    public function test_operational_admin_is_not_a_super_admin(): void
    {
        $user = new User();
        $user->setRelation('roles', collect([
            new Role(['name' => 'admin']),
        ]));

        $this->assertFalse($user->isSuperAdmin());
        $this->assertTrue($user->hasAnyRole('admin'));
        $this->assertFalse($user->hasAnyRole('super_admin'));
    }
}
