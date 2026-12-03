<?php

use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the permission used by the Major Programs frontend gate. */
return new class extends Migration
{
    public function up(): void
    {
        $permission = collect(PermissionSeeder::permissions())
            ->firstWhere('name', 'major-programs.manage');

        if ($permission === null) {
            return;
        }

        $id = DB::table('permissions')->where('name', $permission['name'])->value('id');
        if ($id === null) {
            $id = DB::table('permissions')->insertGetId([
                'name' => $permission['name'],
                'description' => $permission['description'],
                'resource' => $permission['resource'],
                'action' => $permission['action'],
                'module' => $permission['module'],
            ]);
        }

        $grants = PermissionSeeder::rolePermissionNames();
        $grants['super_admin'] = [$permission['name']];
        $roleIds = DB::table('roles')->whereIn('name', array_keys($grants))->pluck('id', 'name');
        $rows = [];
        foreach ($grants as $roleName => $permissionNames) {
            if (! isset($roleIds[$roleName]) || ! in_array($permission['name'], $permissionNames, true)) {
                continue;
            }
            $rows[] = ['role_id' => $roleIds[$roleName], 'permission_id' => $id];
        }

        DB::table('role_permissions')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        // Data repair: keep the catalog row and grants intact on rollback.
    }
};
