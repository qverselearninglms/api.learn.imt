<?php

namespace Database\Seeders;

use App\Models\Auth\Permission;
use App\Models\Auth\Role;

/**
 * Session promotion, session standing and carryovers (A47), §12. Mirrors
 * ResultPermissions.php's shape so PermissionSeeder and a one-off data
 * migration can both call it. Only progression.* and standings.* rows are
 * touched; every other permission a role has is left alone.
 */
final class ProgressionPermissions
{
    /** @return array<string, string> name => description */
    public static function catalog(): array
    {
        return [
            'progression.policy.view' => 'View a major program\'s promotion policy',
            'progression.policy.manage' => 'Edit a major program\'s promotion policy',
            'progression.readiness.view' => 'View semester rollover / session close readiness',
            'progression.session.lock' => 'Lock a semester/session and activate the next one',
            'progression.run.view' => 'View promotion runs and their items',
            'progression.run.create' => 'Create, refresh or discard a promotion run',
            'progression.run.override' => 'Override a student\'s outcome in a promotion run',
            'progression.run.commit' => 'Commit a promotion run',
            'progression.run.reverse' => 'Reverse a committed promotion run',
            'standings.view' => 'View a student\'s session standing history and outstanding courses',
            'standings.debt_override' => 'Grant or remove a debt override on a student\'s session standing',
            // Exam clearance (docs/two-phase-progression/API_CONTRACTS.md §6), 2026-11-24.
            'progression.exam_clearance.view' => 'View students\' exam clearance (tuition) status and the Moodle exam-lock sync state',
            'progression.exam_clearance.override' => 'Set or clear a student\'s exam clearance override for a semester',
            'progression.exam_clearance.sync' => 'Re-sync the Moodle "Exam cleared" groups for a semester',
            // invoices.waive: reused as fee-management.waive (already live, B17) — not re-seeded here.
        ];
    }

    /** @return array<string, list<string>> */
    public static function roleMap(): array
    {
        $all = array_keys(self::catalog());

        return [
            'admin' => $all,
            'bursary' => ['standings.view', 'progression.exam_clearance.view'],
            'director' => ['progression.exam_clearance.view'],
            'dean' => ['standings.view'],
            'hod' => ['standings.view'],
        ];
    }

    public static function upsertCatalog(): void
    {
        foreach (self::catalog() as $name => $description) {
            [$resource, $action] = explode('.', $name, 2);
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['description' => $description, 'resource' => $resource, 'action' => $action, 'module' => 'progression']
            );
        }
    }

    public static function syncRoles(): void
    {
        $names = array_keys(self::catalog());
        $ids = Permission::query()->whereIn('name', $names)->pluck('id', 'name');

        $superAdmin = Role::query()->where('name', 'super_admin')->first();
        $superAdmin?->permissions()->syncWithoutDetaching($ids->values()->all());

        foreach (self::roleMap() as $roleName => $roleNames) {
            $role = Role::query()->where('name', $roleName)->first();
            if (! $role instanceof Role) {
                continue;
            }
            $role->permissions()->syncWithoutDetaching($ids->only($roleNames)->values()->all());
        }
    }
}
