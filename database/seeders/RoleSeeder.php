<?php

namespace Database\Seeders;

use App\Models\Auth\Role;
use Illuminate\Database\Seeder;

/**
 * Seeds the canonical set of roles the app authorizes against. `super_admin`
 * is the only role with unconditional access (see `User::hasAnyRole()`);
 * every other role is scoped to whatever each controller explicitly checks
 * for. Matches existing role rows by name so it's safe to re-run.
 */
class RoleSeeder extends Seeder
{
    /** Upserts every canonical role by name, leaving existing IDs (and their user assignments) untouched. */
    public function run(): void
    {
        $roles = [
            [
                'name' => 'admin',
                'description' => 'System administrators with operational management access.',
            ],
            [
                'name' => 'super_admin',
                'description' => 'Top-level administrators with unconditional access to every endpoint.',
            ],
            [
                'name' => 'staff',
                'description' => 'Administrative staff with operational access to student and tutor records.',
            ],
            [
                'name' => 'applicant',
                'description' => 'Newly registered accounts awaiting admission; promoted to student once a Student record exists.',
            ],
            [
                'name' => 'student',
                'description' => 'Students who can access their own academic profile and related services.',
            ],
            [
                'name' => 'tutor',
                'description' => 'Tutors who manage course offerings, grades, and attendance for their courses.',
            ],
            [
                'name' => 'hod',
                'description' => 'Heads of department who approve submitted grades within their department.',
            ],
            [
                'name' => 'dean',
                'description' => 'Deans with oversight of faculties within their remit.',
            ],
            [
                'name' => 'bursary',
                'description' => 'Bursary staff with access to payment and finance records.',
            ],
            [
                'name' => 'director',
                'description' => 'Directors with institutional oversight responsibilities.',
            ],
            [
                'name' => 'guest',
                'description' => 'General authenticated users for shared platform access.',
            ],
        ];

        foreach ($roles as $role) {
            Role::query()->updateOrCreate(
                ['name' => $role['name']],
                ['description' => $role['description']]
            );
        }
    }
}
