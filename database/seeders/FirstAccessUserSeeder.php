<?php

namespace Database\Seeders;

use App\Models\Auth\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds one login per role (documented in BRUNO_TESTING_GUIDE.md, password
 * `Password@123`) so QA can manually test any role without hand-assigning
 * roles first. Skips a role entirely if it isn't in the `roles` table yet,
 * so this must run after `RoleSeeder`.
 */
class FirstAccessUserSeeder extends Seeder
{
    /** Upserts each per-role test account by email and attaches its role. */
    public function run(): void
    {
        $users = [
            [
                'role' => 'super_admin',
                'email' => 'super.admin@qhub.local',
                'username' => 'super_admin',
                'first_name' => 'Super',
                'last_name' => 'Administrator',
                'phone_number' => '08000000000',
            ],
            [
                'role' => 'admin',
                'email' => 'admin@qhub.local',
                'username' => 'admin',
                'first_name' => 'System',
                'last_name' => 'Administrator',
                'phone_number' => '08000000001',
            ],
            [
                'role' => 'staff',
                'email' => 'staff@qhub.local',
                'username' => 'staff',
                'first_name' => 'Operations',
                'last_name' => 'Staff',
                'phone_number' => '08000000002',
            ],
            [
                'role' => 'student',
                'email' => 'student@qhub.local',
                'username' => 'student',
                'first_name' => 'Default',
                'last_name' => 'Student',
                'phone_number' => '08000000003',
            ],
            [
                'role' => 'tutor',
                'email' => 'lecturer@qhub.local',
                'username' => 'lecturer',
                'first_name' => 'Default',
                'last_name' => 'Lecturer',
                'phone_number' => '08000000005',
            ],
            [
                'role' => 'hod',
                'email' => 'hod@qhub.local',
                'username' => 'hod',
                'first_name' => 'Default',
                'last_name' => 'HOD',
                'phone_number' => '08000000006',
            ],
            [
                'role' => 'dean',
                'email' => 'dean@qhub.local',
                'username' => 'dean',
                'first_name' => 'Default',
                'last_name' => 'Dean',
                'phone_number' => '08000000007',
            ],
            [
                'role' => 'bursary',
                'email' => 'bursary@qhub.local',
                'username' => 'bursary',
                'first_name' => 'Default',
                'last_name' => 'Bursary',
                'phone_number' => '08000000008',
            ],
            [
                'role' => 'director',
                'email' => 'director@qhub.local',
                'username' => 'director',
                'first_name' => 'Default',
                'last_name' => 'Director',
                'phone_number' => '08000000009',
            ],
            [
                'role' => 'guest',
                'email' => 'user@qhub.local',
                'username' => 'user',
                'first_name' => 'General',
                'last_name' => 'User',
                'phone_number' => '08000000004',
            ],
        ];

        foreach ($users as $userData) {
            $role = Role::query()->where('name', $userData['role'])->first();

            if (! $role instanceof Role) {
                continue;
            }

            $user = User::query()->updateOrCreate(
                ['email' => $userData['email']],
                [
                    'username' => $userData['username'],
                    'password_hash' => Hash::make('Password@123'),
                    'first_name' => $userData['first_name'],
                    'middle_name' => null,
                    'last_name' => $userData['last_name'],
                    'phone_number' => $userData['phone_number'],
                    'is_active' => true,
                    'is_verified' => true,
                ]
            );

            $user->roles()->syncWithoutDetaching([$role->id]);
        }
    }
}
