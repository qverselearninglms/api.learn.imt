<?php

namespace App\Modules\InstanceReset;

use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Instance reset (proposal, 2026-10-05) — API_CONTRACTS.md §5,
 * BACKEND_HANDOFF.md §2.2. Resolves a set of requested group keys into the
 * full set of tables a reset of those groups touches, their row counts,
 * the Moodle entity counts, and the survivor set. One resolver serves both
 * the preview (counts only, nothing deleted) and the job (same closure,
 * then actually deletes).
 */
class ClosureResolver
{
    /**
     * @param list<string> $requestedGroupKeys
     * @return array{resolvedGroups: list<string>, tables: list<string>, survivorUserIds: list<int>}
     */
    public function resolveGroups(array $requestedGroupKeys): array
    {
        $resolved = [];
        $queue = $requestedGroupKeys;
        while ($queue !== []) {
            $g = array_shift($queue);
            if (isset($resolved[$g])) {
                continue;
            }
            $resolved[$g] = true;
            foreach (ResetCatalogue::GROUP_CASCADES_TO[$g] ?? [] as $next) {
                if (! isset($resolved[$next])) {
                    $queue[] = $next;
                }
            }
        }

        $resolvedKeys = array_keys($resolved);
        $tables = [];
        foreach (ResetCatalogue::allTables() as $t) {
            if (in_array(ResetCatalogue::groupOf($t), $resolvedKeys, true)) {
                $tables[] = $t;
            }
        }

        // Admissions or students without `accounts` (2026-11-19): their
        // applicant-only / student-only logins still go, through the role
        // split in usersToDelete(), so the account tables join the run
        // without the rest of the accounts group (staff logins and profiles).
        if (! isset($resolved['accounts']) && (isset($resolved['admissions']) || isset($resolved['students']))) {
            foreach (ResetCatalogue::RESET_PARTIAL_TABLES as $t) {
                if (! in_array($t, $tables, true)) {
                    $tables[] = $t;
                }
            }
        }

        return [
            'resolvedGroups' => $this->orderGroups($resolvedKeys),
            'tables' => ReferenceGraph::deletionOrder($tables),
            'survivorUserIds' => $this->survivorUserIds(),
        ];
    }

    /** @return list<int> every user with a super_admin role grant */
    public function survivorUserIds(): array
    {
        return UserRole::query()
            ->whereHas('role', fn ($q) => $q->where('name', 'super_admin'))
            ->pluck('user_id')->unique()->values()->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Row count a reset of $tables would delete, right now, for one table.
     * `users` is handled by the caller (InstanceResetService::usersRowCount())
     * since its count depends on which OTHER groups are in the closure
     * (role split, §4 of BACKEND_HANDOFF.md) — this method is never called
     * for it directly from the preview loop.
     */
    public function tableRowCount(string $table): int
    {
        // A table the catalogue knows about but that doesn't exist yet in
        // THIS database (a migration not yet run) is 0 rows, not an error
        // - same Schema::hasTable() guard this codebase already uses
        // everywhere else for a migration that hasn't landed yet (e.g.
        // PaymentService::initiatePayment()'s own routingMigrated check).
        if (! DB::getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return (int) DB::table($table)->count();
    }

    /**
     * users split by role (BACKEND_HANDOFF.md §4): which non-survivor user
     * ids a reset of $resolvedGroups would delete. A user with ANY role
     * outside {student, applicant, guest} keeps their login unless
     * `accounts` itself is in the closure.
     *
     * @param list<string> $resolvedGroups
     * @return list<int>
     */
    public function usersToDelete(array $resolvedGroups): array
    {
        $survivors = $this->survivorUserIds();

        if (in_array('accounts', $resolvedGroups, true)) {
            return User::query()->whereNotIn('id', $survivors ?: [0])->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $onlyRoles = [];
        if (in_array('students', $resolvedGroups, true)) {
            $onlyRoles[] = 'student';
        }
        if (in_array('admissions', $resolvedGroups, true)) {
            $onlyRoles[] = 'applicant';
        }
        if ($onlyRoles === []) {
            return [];
        }

        // A user whose EVERY role is in {student, applicant, guest} (minus
        // whichever of student/applicant isn't in $onlyRoles this time) is
        // deleted; one holding any other role (staff, tutor, admin...) or
        // the complementary student/applicant role not requested keeps
        // their login. Computed as: every user, minus anyone with a role
        // outside {student, applicant, guest} entirely, filtered to only
        // those whose roles are a subset of $onlyRoles plus guest.
        $allowedRoleNames = array_merge($onlyRoles, ['guest']);

        $userIdsWithDisallowedRole = UserRole::query()
            ->whereHas('role', fn ($q) => $q->whereNotIn('name', $allowedRoleNames))
            ->pluck('user_id')->unique()->all();

        return User::query()
            ->whereNotIn('id', $survivors ?: [0])
            ->whereNotIn('id', $userIdsWithDisallowedRole ?: [0])
            ->whereHas('userRoles', fn ($q) => $q->whereIn('role_id', fn ($rq) => $rq->select('id')->from('roles')->whereIn('name', $onlyRoles)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param list<string> $keys @return list<string> in display order */
    private function orderGroups(array $keys): array
    {
        $order = array_column(ResetCatalogue::groups(), 'order', 'key');
        usort($keys, fn ($a, $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return $keys;
    }
}
