<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames existing role rows in place (so current user_roles assignments
 * survive unchanged) and adds the roles missing from the canonical set:
 * student, tutor, staff, hod, dean, bursary, director, admin, super_admin,
 * guest.
 */
return new class extends Migration
{
    /** Renames `lecturer`→`tutor` and `user`→`guest` by row update, then upserts the four new roles. */
    public function up(): void
    {
        DB::table('roles')->where('name', 'lecturer')->update([
            'name' => 'tutor',
            'description' => 'Tutors who manage course offerings, grades, and attendance for their courses.',
            'updated_at' => now(),
        ]);

        DB::table('roles')->where('name', 'user')->update([
            'name' => 'guest',
            'description' => 'General authenticated users for shared platform access.',
            'updated_at' => now(),
        ]);

        $newRoles = [
            ['name' => 'super_admin', 'description' => 'Top-level administrators with unconditional access to every endpoint.'],
            ['name' => 'dean', 'description' => 'Deans with oversight of faculties within their remit.'],
            ['name' => 'bursary', 'description' => 'Bursary staff with access to payment and finance records.'],
            ['name' => 'director', 'description' => 'Directors with institutional oversight responsibilities.'],
        ];

        foreach ($newRoles as $role) {
            DB::table('roles')->updateOrInsert(
                ['name' => $role['name']],
                [
                    'description' => $role['description'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    /** Reverses the renames and deletes the roles this migration added. */
    public function down(): void
    {
        DB::table('roles')->where('name', 'tutor')->update(['name' => 'lecturer', 'updated_at' => now()]);
        DB::table('roles')->where('name', 'guest')->update(['name' => 'user', 'updated_at' => now()]);
        DB::table('roles')->whereIn('name', ['super_admin', 'dean', 'bursary', 'director'])->delete();
    }
};
