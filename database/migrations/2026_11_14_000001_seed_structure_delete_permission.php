<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * docs/structure-deletion/API_CONTRACT.md "Permission" — deploys never run
 * PermissionSeeder (see 2026_10_12_000001_seed_missing_permissions.php), so
 * the new `structure.delete` permission is inserted here and granted to
 * super_admin only. Idempotent; existing rows and grants are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('permissions')->where('name', 'structure.delete')
            ->orWhere(fn ($q) => $q->where('resource', 'structure')->where('action', 'delete'))
            ->value('id');

        if ($id === null) {
            $id = DB::table('permissions')->insertGetId([
                'name' => 'structure.delete',
                'description' => 'Delete academic-structure records after reviewing and resolving every dependent record',
                'resource' => 'structure',
                'action' => 'delete',
                'module' => 'academics',
            ]);
        }

        $superAdmin = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($superAdmin !== null) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        // Data repair; nothing to undo.
    }
};
