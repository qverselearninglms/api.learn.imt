<?php

namespace App\Console\Commands;

use Database\Seeders\PaymentRoutingPermissions;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProgressionPermissions;
use Database\Seeders\ResultPermissions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives every built-in role its default permissions when it has none, and
 * adds any catalogue permission the database is missing. Run by every
 * deploy right after RoleSeeder.
 *
 * Found live 2026-11-12: admins saw empty pages. On a fresh database the
 * deploy runs `migrate` before `db:seed --class=RoleSeeder`, so the
 * permission migrations inserted every permission while no roles existed
 * and granted them to nobody; RoleSeeder then created admin, staff, etc.
 * with zero permissions, and nothing ever granted them later. super_admin
 * bypasses permission checks, which hid the problem.
 *
 * Safe to run any number of times. A role that already has permissions is
 * left exactly as an admin set it, except that newly added catalogue
 * permissions are granted to the roles that get them by default.
 */
class RepairRolePermissions extends Command
{
    protected $signature = 'permissions:repair {--dry-run : Only report what would change}';

    protected $description = 'Grant default permissions to built-in roles that have none, and add missing catalogue permissions';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $catalogue = $this->catalogue();
        $defaults = $this->defaults();

        $result = DB::transaction(function () use ($catalogue, $defaults, $dry) {
            $existing = DB::table('permissions')->get(['id', 'name', 'resource', 'action']);
            $ids = $existing->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
            $pairs = $existing->map(fn ($p) => $p->resource . '.' . $p->action)->flip()->all();

            $added = [];
            foreach ($catalogue as $name => $p) {
                if (isset($ids[$name]) || isset($pairs[$p['resource'] . '.' . $p['action']])) {
                    continue;
                }
                $added[] = $name;
                if (! $dry) {
                    $ids[$name] = (int) DB::table('permissions')->insertGetId($p + ['name' => $name]);
                }
            }

            $roles = DB::table('roles')->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
            $counts = DB::table('role_permissions')->select('role_id', DB::raw('COUNT(*) as n'))->groupBy('role_id')->pluck('n', 'role_id')->all();

            $report = [];
            foreach ($defaults as $role => $names) {
                if (! isset($roles[$role])) {
                    continue;
                }
                $roleId = $roles[$role];
                $empty = (int) ($counts[$roleId] ?? 0) === 0;
                // An empty role gets its full default set; a configured role
                // only gets permissions that did not exist before this run.
                $grant = $empty ? $names : array_values(array_intersect($names, $added));
                $rows = [];
                foreach (array_unique($grant) as $name) {
                    if (isset($ids[$name])) {
                        $rows[] = ['role_id' => $roleId, 'permission_id' => $ids[$name]];
                    }
                }
                if ($rows === [] && ! ($dry && $grant !== [])) {
                    continue;
                }
                if (! $dry) {
                    DB::table('role_permissions')->insertOrIgnore($rows);
                }
                $report[] = [$role, $empty ? 'had none' : 'new permissions only', $dry ? count($grant) : count($rows)];
            }

            return [$added, $report];
        });

        [$added, $report] = $result;
        $this->line(($dry ? '[dry run] ' : '') . count($added) . ' missing permission(s) ' . ($dry ? 'would be ' : '') . 'added.');
        if ($report === []) {
            $this->info('Every built-in role already has its permissions.');
        } else {
            $this->table(['Role', 'Reason', 'Permissions granted'], $report);
        }

        return self::SUCCESS;
    }

    /** @return array<string, array{description: string, resource: string, action: string, module: string}> */
    private function catalogue(): array
    {
        $out = [];
        foreach (PermissionSeeder::permissions() as $p) {
            $out[$p['name']] = ['description' => $p['description'], 'resource' => $p['resource'], 'action' => $p['action'], 'module' => $p['module']];
        }
        // Same module names the seeders themselves write.
        foreach (['grades' => ResultPermissions::catalog(), 'progression' => ProgressionPermissions::catalog(), 'finance' => PaymentRoutingPermissions::catalog()] as $module => $extra) {
            foreach ($extra as $name => $description) {
                if (isset($out[$name])) {
                    continue;
                }
                [$resource, $action] = explode('.', $name, 2);
                $out[$name] = ['description' => $description, 'resource' => $resource, 'action' => $action, 'module' => $module];
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> role => default permission names */
    private function defaults(): array
    {
        $map = PermissionSeeder::rolePermissionNames();
        foreach ([ResultPermissions::roleMap(), ProgressionPermissions::roleMap(), PaymentRoutingPermissions::roleMap()] as $extra) {
            foreach ($extra as $role => $names) {
                $map[$role] = array_values(array_unique([...($map[$role] ?? []), ...$names]));
            }
        }
        $map['super_admin'] = array_keys($this->catalogue());

        return $map;
    }
}
