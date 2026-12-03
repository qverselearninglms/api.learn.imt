<?php

use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Found live 2026-10-12: production's permissions table had no
 * my-application.view / my-application.submit — deploys never run
 * PermissionSeeder — so every applicant hit "Access Restricted" on
 * /process-admission, and the Roles screen couldn't grant it (it only lists
 * permissions that exist). Same drift as feature_registry (2026_10_09_000002).
 *
 * Inserts every catalogue permission that's missing (by name, or by its
 * unique resource + action), then grants ONLY those newly inserted ones to
 * the roles the seeder gives them to, and to super_admin. Existing
 * permissions and every existing role grant are left exactly as an admin set
 * them — a permission an admin removed from a role is never re-granted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $existing = DB::table('permissions')->get(['name', 'resource', 'action']);
        $names = $existing->pluck('name')->all();
        $pairs = $existing->map(fn ($p) => $p->resource.'.'.$p->action)->all();

        $inserted = [];
        foreach (PermissionSeeder::permissions() as $permission) {
            $pair = $permission['resource'].'.'.$permission['action'];
            if (in_array($permission['name'], $names, true) || in_array($pair, $pairs, true)) {
                continue;
            }

            $inserted[$permission['name']] = DB::table('permissions')->insertGetId([
                'name' => $permission['name'],
                'description' => $permission['description'],
                'resource' => $permission['resource'],
                'action' => $permission['action'],
                'module' => $permission['module'],
            ]);
            $names[] = $permission['name'];
            $pairs[] = $pair;
        }

        if ($inserted === []) {
            return;
        }

        $grants = PermissionSeeder::rolePermissionNames();
        $grants['super_admin'] = array_keys($inserted);
        $roleIds = DB::table('roles')->whereIn('name', array_keys($grants))->pluck('id', 'name');

        $rows = [];
        foreach ($grants as $roleName => $permissionNames) {
            if (! isset($roleIds[$roleName])) {
                continue;
            }
            foreach ($permissionNames as $name) {
                if (isset($inserted[$name])) {
                    $rows[] = ['role_id' => $roleIds[$roleName], 'permission_id' => $inserted[$name]];
                }
            }
        }

        DB::table('role_permissions')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        // Data repair; nothing to undo.
    }
};
