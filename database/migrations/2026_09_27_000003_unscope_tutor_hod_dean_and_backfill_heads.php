<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cross-program teaching (A49) §3 — tutors, HODs and deans are no longer
 * major-program scoped. departments.hod_user_id / faculties.dean_user_id
 * already exist and are the real source of HOD/dean scope going forward
 * (already read by ResultScope). This backfills them from any existing
 * scoped grant (via the user's lecturer/staff department) before
 * collapsing every tutor/hod/dean grant to unscoped, so no access is lost
 * in the same deploy that removes the old scoping mechanism.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('roles')->whereIn('name', ['tutor', 'hod', 'dean'])->pluck('id', 'name');

        // Backfill hod_user_id from each scoped hod grant's own staff.department_id, where a
        // department doesn't already have one and the mapping is unambiguous (exactly one
        // department for that user).
        if ($roleIds->has('hod')) {
            $hodUserIds = DB::table('user_roles')->where('role_id', $roleIds['hod'])->pluck('user_id')->unique();
            foreach ($hodUserIds as $userId) {
                $departmentIds = DB::table('staff')->where('user_id', $userId)->whereNotNull('department_id')->pluck('department_id')->unique();
                if ($departmentIds->count() !== 1) {
                    continue; // ambiguous or none — leave for the registry to set by hand.
                }
                $departmentId = $departmentIds->first();
                $existingHead = DB::table('departments')->where('id', $departmentId)->value('hod_user_id');
                if ($existingHead === null) {
                    DB::table('departments')->where('id', $departmentId)->update(['hod_user_id' => $userId]);
                    Log::info('A49 backfill: department head set', ['departmentId' => $departmentId, 'userId' => $userId]);
                }
            }
        }

        // Same for dean, via faculty_id on their staff row (a dean's own staff profile, if one
        // exists, may not carry a faculty directly — this is best-effort, not exhaustive; ambiguous
        // or undiscoverable cases are logged for the registry rather than guessed at).
        if ($roleIds->has('dean')) {
            $deanUserIds = DB::table('user_roles')->where('role_id', $roleIds['dean'])->pluck('user_id')->unique();
            foreach ($deanUserIds as $userId) {
                $facultyIds = DB::table('staff')
                    ->join('departments', 'departments.id', '=', 'staff.department_id')
                    ->where('staff.user_id', $userId)
                    ->whereNotNull('departments.faculty_id')
                    ->pluck('departments.faculty_id')
                    ->unique();
                if ($facultyIds->count() !== 1) {
                    Log::info('A49 backfill: could not unambiguously derive a faculty for dean grant, needs manual review', ['userId' => $userId]);
                    continue;
                }
                $facultyId = $facultyIds->first();
                $existingDean = DB::table('faculties')->where('id', $facultyId)->value('dean_user_id');
                if ($existingDean === null) {
                    DB::table('faculties')->where('id', $facultyId)->update(['dean_user_id' => $userId]);
                    Log::info('A49 backfill: faculty dean set', ['facultyId' => $facultyId, 'userId' => $userId]);
                }
            }
        }

        // Collapse every tutor/hod/dean grant to unscoped, deduplicating (a user who held the
        // same role scoped to two major programs now needs exactly one unscoped row).
        foreach (['tutor', 'hod', 'dean'] as $roleName) {
            if (! $roleIds->has($roleName)) {
                continue;
            }
            $roleId = $roleIds[$roleName];
            $userIds = DB::table('user_roles')->where('role_id', $roleId)->pluck('user_id')->unique();

            foreach ($userIds as $userId) {
                DB::table('user_roles')->where('role_id', $roleId)->where('user_id', $userId)->delete();
                DB::table('user_roles')->insert([
                    'user_id' => $userId, 'role_id' => $roleId, 'major_program_id' => null, 'created_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Scope data is not reversible — the pre-migration major_program_id values were
        // discarded, and department/faculty head backfills are additive facts, not undone.
    }
};
