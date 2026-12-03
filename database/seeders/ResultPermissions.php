<?php

namespace Database\Seeders;

use App\Models\Auth\Permission;
use App\Models\Auth\Role;

/**
 * Results-from-Moodle contract C6. One place for the results.* catalog and
 * the exact results.* set each role holds, shared by PermissionSeeder and
 * the 2026_09_25_000007 data migration (so production gets it on deploy
 * without anyone running the seeder). Only results.* rows are touched;
 * every other permission a role has is left alone. super_admin gets all.
 *
 * Reshuffle vs. before (audit R3): tutor loses results.submit, HOD loses
 * results.approve, DEAN loses results.manage/publish, and gains the
 * adjust/sync/map/approve set. Existing names are reused.
 */
final class ResultPermissions
{
    /** @return array<string, string> name => description */
    public static function catalog(): array
    {
        return [
            'results.view' => 'View results / result sheets in scope (tutors: own offerings, raw only)',
            'results.view.own' => 'View own published results (student)',
            'results.view.all' => 'View all results',
            'results.export' => 'Export grade/result reports and tables',
            'results.manage' => 'Edit or override results (legacy)',
            'results.sync' => 'Pull grades from Moodle',
            'results.items.map' => 'Map Moodle grade items to CA / EXAM / EXCLUDED',
            'results.adjust' => 'Adjust (normalize) scores within scope',
            'results.adjust.approve' => 'Approve or reject adjustment batches held for approval',
            'results.submit' => 'Submit a result sheet for approval',
            'results.approve' => 'Approve or reject a submitted result sheet',
            'results.reopen' => 'Reopen an approved result sheet back to DRAFT',
            'results.publish' => 'Publish approved results to students',
            'results.amend_published' => 'Amend an already-published grade (super admin)',
            'results.schemes.manage' => 'Manage grading schemes, scales and program overrides',
            'results.policies.manage' => 'Manage per-major-program result policies',
            'results.analytics.view' => 'View institution result analytics',
        ];
    }

    /** @return array<string, list<string>> */
    public static function roleMap(): array
    {
        return [
            'admin' => [
                'results.view', 'results.view.all', 'results.export', 'results.manage', 'results.sync',
                'results.items.map', 'results.adjust', 'results.adjust.approve', 'results.submit',
                'results.approve', 'results.reopen', 'results.publish', 'results.schemes.manage',
                'results.policies.manage', 'results.analytics.view',
            ],
            'dean' => [
                'results.view', 'results.view.all', 'results.export', 'results.sync', 'results.items.map',
                'results.adjust', 'results.submit', 'results.approve', 'results.analytics.view',
            ],
            'hod' => [
                'results.view', 'results.export', 'results.sync', 'results.items.map', 'results.adjust',
                'results.submit', 'results.analytics.view',
            ],
            'tutor' => ['results.view', 'results.export'],
            'director' => ['results.view', 'results.view.all', 'results.analytics.view'],
            'student' => ['results.view.own'],
        ];
    }

    public static function upsertCatalog(): void
    {
        foreach (self::catalog() as $name => $description) {
            [$resource, $action] = explode('.', $name, 2);
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['description' => $description, 'resource' => $resource, 'action' => $action, 'module' => 'grades']
            );
        }
    }

    public static function syncRoles(): void
    {
        $resultIds = Permission::query()->where('name', 'like', 'results.%')->pluck('id', 'name');

        $superAdmin = Role::query()->where('name', 'super_admin')->first();
        $superAdmin?->permissions()->syncWithoutDetaching($resultIds->values()->all());

        foreach (self::roleMap() as $roleName => $names) {
            $role = Role::query()->where('name', $roleName)->first();
            if (! $role instanceof Role) {
                continue;
            }
            $keep = $role->permissions()->where('name', 'not like', 'results.%')->pluck('permissions.id')->all();
            $role->permissions()->sync(array_merge($keep, $resultIds->only($names)->values()->all()));
        }
    }
}
