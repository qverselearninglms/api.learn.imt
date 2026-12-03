<?php

namespace Database\Seeders;

use App\Models\Auth\Permission;
use App\Models\Auth\Role;

/**
 * Payment routing (proposal, 2026-09-29) §6. These six permissions were
 * already created manually on production through the portal's own Roles &
 * Permissions screen (payment-gateways.view id 136, .manage id 137,
 * settlement-accounts.view id 138, .manage id 139, split-rules.view id
 * 140, .manage id 141) — this seeder is idempotent by `name` (same
 * pattern as ProgressionPermissions), so running it against production
 * updates those same rows in place rather than duplicating them, and
 * gives every other environment (local/staging) the same catalog.
 */
final class PaymentRoutingPermissions
{
    /** @return array<string, string> name => description */
    public static function catalog(): array
    {
        return [
            'payment-gateways.view' => 'View configured payment gateways and their routing',
            'payment-gateways.manage' => 'Create, edit, test and delete payment gateways; change program routing',
            'settlement-accounts.view' => 'View settlement bank accounts',
            'settlement-accounts.manage' => 'Create, edit and deactivate settlement bank accounts',
            'split-rules.view' => 'View payment split rules',
            'split-rules.manage' => 'Create, edit and delete payment split rules',
        ];
    }

    /** @return array<string, list<string>> */
    public static function roleMap(): array
    {
        $all = array_keys(self::catalog());
        $scoped = ['settlement-accounts.view', 'settlement-accounts.manage', 'split-rules.view', 'split-rules.manage'];

        return [
            // super_admin gets every one of these via upsertCatalog()'s own
            // super_admin sync below, same pattern as ProgressionPermissions.
            'admin' => $scoped,
            'bursary' => $scoped,
        ];
    }

    public static function upsertCatalog(): void
    {
        foreach (self::catalog() as $name => $description) {
            [$resource, $action] = explode('.', $name, 2);
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['description' => $description, 'resource' => $resource, 'action' => $action, 'module' => 'finance']
            );
        }
    }

    public static function syncRoles(): void
    {
        $names = array_keys(self::catalog());
        $ids = Permission::query()->whereIn('name', $names)->pluck('id', 'name');

        $superAdmin = Role::query()->where('name', 'super_admin')->first();
        $superAdmin?->permissions()->syncWithoutDetaching($ids->values()->all());

        foreach (self::roleMap() as $roleName => $permissionNames) {
            $role = Role::query()->where('name', $roleName)->first();
            if (! $role instanceof Role) {
                continue;
            }
            $role->permissions()->syncWithoutDetaching($ids->only($permissionNames)->values()->all());
        }
    }
}
