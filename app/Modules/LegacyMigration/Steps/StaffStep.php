<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\People;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;

/**
 * Step 4 - tutors (TEACHER) become users + `tutor` role + lecturers rows;
 * ADMIN/MANAGER become users + `admin` role + staff rows. Nobody gets
 * super_admin from the import.
 */
class StaffStep extends Step
{
    public function key(): string
    {
        return 'staff';
    }

    public function title(): string
    {
        return 'Tutors and admins';
    }

    public function description(): string
    {
        return 'Creates accounts for tutors (tutor role) and admins/managers (admin role) with their current passwords. Nobody is made a super admin by the import.';
    }

    public function legacyTables(): array
    {
        return ['users', 'admins'];
    }

    public function legacyCount(\Illuminate\Database\ConnectionInterface $legacy): ?int
    {
        try {
            return $legacy->table('users')->whereNull('deleted_at')->whereIn('role', ['TEACHER', 'ADMIN', 'MANAGER'])->count()
                + ($legacy->getSchemaBuilder()->hasTable('admins') ? $legacy->table('admins')->whereNull('deleted_at')->count() : 0);
        } catch (\Throwable) {
            return null;
        }
    }

    public function entities(): array
    {
        return ['staff_user'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $people = new People($ctx, $lookups);
        $roleMap = config('legacy_migration.roles');

        $this->eachLegacy($ctx, 'users', fn ($u) => $ctx->atomic('staff_user', 'users', $u->id, function () use ($ctx, $lookups, $people, $u, $roleMap) {
            if ($ctx->mapGet('users', $u->id, 'user') !== null) {
                $ctx->skip('staff_user', 'Already migrated in an earlier run (users table).');

                return;
            }
            $roles = $roleMap[$u->role] ?? ['admin'];
            $userId = $people->createUser('users', $u, $roles, null, 'staff_user');
            if ($userId === null) {
                return;
            }

            $departmentId = $lookups->departmentId($u->department_id);
            $common = [
                'user_id' => $userId,
                'staff_number' => 'ODL-STF-' . $u->id,
                'gender' => LegacyValues::gender($u->gender),
                'nationality' => LegacyValues::text($u->nationality, 60),
                'state_of_origin' => LegacyValues::text($u->state, 50),
                'is_active' => ($u->status ?? 'active') !== 'suspended',
                'imported_at' => now(),
            ];

            if ($u->role === 'TEACHER') {
                if ($departmentId === null) {
                    throw new \RuntimeException('No department to put this tutor in (run the structure step).');
                }
                $id = $ctx->insert('lecturers', $common + [
                    'department_id' => $departmentId,
                    'designation' => config('legacy_migration.defaults.designation'),
                ]);
                $ctx->mapPut('users', $u->id, 'lecturer', 'lecturers', $id);
            } else {
                $id = $ctx->insert('staff', $common + [
                    'department_id' => $departmentId,
                    'designation' => $u->role === 'MANAGER' ? 'Manager' : 'Administrator',
                    'job_title' => $u->role === 'MANAGER' ? 'Manager' : 'Administrator',
                ]);
                $ctx->mapPut('users', $u->id, 'staff', 'staff', $id);
            }

            $ctx->mapPut('users', $u->id, 'user', 'users', $userId);
            $ctx->mapPut('users', $u->id, 'staff_user', 'users', $userId);
            $ctx->count('staff_user', 'created');
        }), fn ($q) => $q->whereNull('deleted_at')->whereIn('role', ['TEACHER', 'ADMIN', 'MANAGER']), 'Tutors and admins');

        // The old portal's separate admin accounts (`admin` guard). They keep
        // their password and get the admin role - never super_admin.
        if (! $this->legacyHas($ctx, 'admins')) {
            return;
        }
        $this->eachLegacy($ctx, 'admins', fn ($a) => $ctx->atomic('staff_user', 'admins', $a->id, function () use ($ctx, $people, $a) {
            if ($ctx->mapGet('admins', $a->id, 'user') !== null) {
                $ctx->skip('staff_user', 'Already migrated in an earlier run (admins table).');

                return;
            }
            $userId = $people->createUser('admins', $a, ['admin'], null, 'staff_user');
            if ($userId === null) {
                return;
            }
            if ($userId < 0 || ! DB::table('staff')->where('user_id', $userId)->exists()) {
                $id = $ctx->insert('staff', [
                    'user_id' => $userId,
                    'staff_number' => 'ODL-ADM-' . $a->id,
                    'designation' => 'Administrator',
                    'job_title' => 'Administrator',
                    'is_active' => true,
                    'imported_at' => now(),
                ]);
                $ctx->mapPut('admins', $a->id, 'staff', 'staff', $id);
            }
            $ctx->mapPut('admins', $a->id, 'user', 'users', $userId);
            $ctx->mapPut('admins', $a->id, 'staff_user', 'users', $userId);
            $ctx->count('staff_user', 'created');
        }), fn ($q) => $q->whereNull('deleted_at'), 'Old portal admins');
    }
}
