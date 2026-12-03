<?php

namespace App\Console\Commands;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Edit an admin's record and the major programmes they are limited to
 * (2026-11-12). Major programmes are how this app gates what an admin sees:
 * each role grant (user_roles row) can carry a major_program_id, and an
 * admin with any such grant sees only students, applicants, invoices and
 * offerings under those major programmes. With none they see everything.
 *
 * Examples:
 *   php artisan qhub:admin --list
 *   php artisan qhub:admin jane@esut.edu.ng                       (show)
 *   php artisan qhub:admin jane@esut.edu.ng --major-program=ODL   (limit to ODL)
 *   php artisan qhub:admin jane@esut.edu.ng --all-major-programs  (remove the limit)
 *   php artisan qhub:admin jane@esut.edu.ng --first-name=Jane --add-role=bursary
 *   php artisan qhub:admin --assign-programmes=ODL                (fix programmes with no major programme)
 */
class EditAdminCommand extends Command
{
    protected $signature = 'qhub:admin
        {user? : Email, username or id of the account}
        {--list : List every admin-type account with its roles and major programmes}
        {--first-name=} {--middle-name=} {--last-name=} {--email=} {--username=} {--phone=}
        {--active= : yes or no}
        {--add-role=* : Give this role (name), e.g. admin, staff, bursary, director}
        {--remove-role=* : Take this role away}
        {--major-program=* : Limit to exactly these major programmes (code, name or id); repeat for several}
        {--add-major-program=* : Add a major programme to the current limit}
        {--remove-major-program=* : Remove a major programme from the current limit}
        {--all-major-programs : Remove the limit: sees every major programme}
        {--assign-programmes= : Give every programme with no major programme this one (code, name or id)}
        {--dry-run : Show what would change, change nothing}';

    protected $description = "Edit an admin's record, roles and the major programmes they can see.";

    /** Roles a major-programme limit never applies to (their reach is set another way). */
    private const UNSCOPED_ROLES = ['super_admin', 'student', 'applicant', 'tutor', 'hod', 'dean'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        if ($this->option('list')) {
            $this->listAdmins();

            return self::SUCCESS;
        }

        if (($code = $this->option('assign-programmes')) !== null) {
            $status = $this->assignProgrammes((string) $code, $dry);
            if ($status !== self::SUCCESS || $this->argument('user') === null) {
                return $status;
            }
        }

        if ($this->argument('user') === null) {
            $this->error('Name the account (email, username or id), or use --list or --assign-programmes.');

            return self::FAILURE;
        }

        $user = $this->findUser((string) $this->argument('user'));
        if ($user === null) {
            $this->error('No account with that email, username or id.');

            return self::FAILURE;
        }

        $this->line('<options=bold>Before</>');
        $this->show($user);

        $changed = false;
        try {
            DB::transaction(function () use ($user, $dry, &$changed) {
                // Every write is skipped on --dry-run; all three always run.
                $changed = (bool) ($this->editRecord($user, $dry) | $this->editRoles($user, $dry) | $this->editMajorPrograms($user, $dry));
            });
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }

        if (! $changed) {
            return self::SUCCESS;
        }
        if ($dry) {
            $this->warn('Dry run: nothing was saved.');

            return self::SUCCESS;
        }

        Log::info('qhub:admin edited an account', ['userId' => $user->id, 'options' => array_filter($this->options())]);
        $this->newLine();
        $this->line('<options=bold>After</>');
        $this->show($user->fresh());

        return self::SUCCESS;
    }

    private function findUser(string $key): ?User
    {
        return User::query()
            ->where('email', $key)
            ->orWhere('username', $key)
            ->when(ctype_digit($key), fn ($q) => $q->orWhere('id', (int) $key))
            ->first();
    }

    private function editRecord(User $user, bool $dry): bool
    {
        $map = ['first-name' => 'first_name', 'middle-name' => 'middle_name', 'last-name' => 'last_name', 'email' => 'email', 'username' => 'username', 'phone' => 'phone_number'];
        $values = [];
        foreach ($map as $option => $column) {
            if ($this->option($option) !== null) {
                $values[$column] = trim((string) $this->option($option));
            }
        }
        if (($active = $this->option('active')) !== null) {
            $values['is_active'] = in_array(strtolower((string) $active), ['yes', 'y', 'true', '1'], true);
        }
        if ($values === []) {
            return false;
        }

        $validator = Validator::make($values, [
            'email' => ['sometimes', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'username' => ['sometimes', 'string', 'max:100', 'unique:users,username,'.$user->id],
            'first_name' => ['sometimes', 'string', 'max:100'],
            'middle_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'phone_number' => ['sometimes', 'string', 'max:20'],
        ]);
        if ($validator->fails()) {
            throw new \InvalidArgumentException(implode(' ', $validator->errors()->all()));
        }

        foreach ($values as $column => $value) {
            $this->line("  $column: ".var_export($user->{$column}, true).' -> '.var_export($value, true));
        }
        if (! $dry) {
            $user->forceFill($values)->save();
        }

        return true;
    }

    private function editRoles(User $user, bool $dry): bool
    {
        $add = array_filter(array_map('strtolower', (array) $this->option('add-role')));
        $remove = array_filter(array_map('strtolower', (array) $this->option('remove-role')));
        if ($add === [] && $remove === []) {
            return false;
        }
        if (in_array('super_admin', $add, true)) {
            throw new \InvalidArgumentException('super_admin cannot be given with this command (use qhub:create-admin --roles=super_admin).');
        }

        // A new role carries the account's current major-programme limit.
        $limit = $this->currentLimit($user);
        foreach ($add as $name) {
            $role = Role::query()->whereRaw('LOWER(name) = ?', [$name])->first();
            if ($role === null) {
                throw new \InvalidArgumentException("Role \"$name\" does not exist. Roles: ".Role::query()->orderBy('name')->pluck('name')->implode(', ').'.');
            }
            $scoped = ! in_array($name, self::UNSCOPED_ROLES, true) && $limit !== null;
            foreach ($scoped ? $limit : [null] as $majorId) {
                if (! $dry) {
                    UserRole::query()->firstOrCreate(['user_id' => $user->id, 'role_id' => $role->id, 'major_program_id' => $majorId]);
                }
            }
            $this->line("  + role $name");
        }
        foreach ($remove as $name) {
            $roleId = Role::query()->whereRaw('LOWER(name) = ?', [$name])->value('id');
            if ($roleId === null) {
                throw new \InvalidArgumentException("Role \"$name\" does not exist.");
            }
            if (! $dry) {
                UserRole::query()->where('user_id', $user->id)->where('role_id', $roleId)->delete();
            }
            $this->line("  - role $name");
        }

        return true;
    }

    private function editMajorPrograms(User $user, bool $dry): bool
    {
        $exact = (array) $this->option('major-program');
        $add = (array) $this->option('add-major-program');
        $remove = (array) $this->option('remove-major-program');
        $all = (bool) $this->option('all-major-programs');
        if ($exact === [] && $add === [] && $remove === [] && ! $all) {
            return false;
        }
        if ($all && ($exact !== [] || $add !== [] || $remove !== [])) {
            throw new \InvalidArgumentException('--all-major-programs cannot be combined with the other major-programme options.');
        }
        if ($user->isSuperAdmin()) {
            throw new \InvalidArgumentException('A super admin always sees every major programme; there is no limit to set.');
        }

        $current = $this->currentLimit($user);
        $target = match (true) {
            $all => null,
            $exact !== [] => $this->majorIds($exact),
            default => array_values(array_diff(array_unique(array_merge($current ?? [], $this->majorIds($add))), $this->majorIds($remove))),
        };
        if ($target === []) {
            throw new \InvalidArgumentException('That would leave no major programme, so the account would see nothing. Use --all-major-programs to remove the limit instead.');
        }

        $roles = UserRole::query()->where('user_id', $user->id)->with('role')->get()
            ->filter(fn ($ur) => $ur->role !== null && ! in_array(strtolower($ur->role->name), self::UNSCOPED_ROLES, true))
            ->groupBy('role_id');
        if ($roles->isEmpty()) {
            throw new \InvalidArgumentException('The account has no admin-type role (admin, staff, bursary, director...) to limit. Give one with --add-role first.');
        }

        $this->line('  major programmes: '.$this->describeLimit($current).' -> '.$this->describeLimit($target));
        if (! $dry) {
            foreach ($roles->keys() as $roleId) {
                UserRole::query()->where('user_id', $user->id)->where('role_id', $roleId)->delete();
                foreach ($target ?? [null] as $majorId) {
                    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $roleId, 'major_program_id' => $majorId]);
                }
            }
        }

        return true;
    }

    /** @return list<int>|null null = no limit */
    private function currentLimit(User $user): ?array
    {
        $scope = $user->majorProgramScope();

        return $scope === 'ALL' ? null : array_map(fn ($m) => (int) $m['id'], $scope);
    }

    /**
     * @param  list<string>  $keys  codes, names or ids
     * @return list<int>
     */
    private function majorIds(array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) {
            $id = $this->majorId((string) $key);
            if ($id === null) {
                throw new \InvalidArgumentException("No major programme \"$key\". Major programmes: ".DB::table('major_programs')->orderBy('id')->get(['id', 'code', 'name'])->map(fn ($m) => "#$m->id $m->code ($m->name)")->implode(', ').'.');
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    private function majorId(string $key): ?int
    {
        $id = DB::table('major_programs')
            ->where(fn ($q) => $q->whereRaw('LOWER(code) = ?', [strtolower($key)])->orWhereRaw('LOWER(name) = ?', [strtolower($key)])
                ->when(ctype_digit($key), fn ($w) => $w->orWhere('id', (int) $key)))
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function describeLimit(?array $ids): string
    {
        if ($ids === null) {
            return 'all (no limit)';
        }

        return DB::table('major_programs')->whereIn('id', $ids ?: [0])->orderBy('id')->get(['code', 'name'])->map(fn ($m) => "$m->code ($m->name)")->implode(', ') ?: 'none';
    }

    private function show(User $user): void
    {
        $grants = UserRole::query()->where('user_id', $user->id)->with(['role', 'majorProgram'])->get();
        $limit = $this->currentLimit($user);

        $this->table(['Field', 'Value'], [
            ['Account', "#$user->id ".trim("$user->first_name $user->middle_name $user->last_name")],
            ['Email / username', "$user->email / $user->username"],
            ['Phone', $user->phone_number ?? '-'],
            ['Active', $user->is_active ? 'yes' : 'NO (cannot log in)'],
            ['Roles', $grants->map(fn ($g) => ($g->role->name ?? '?').($g->majorProgram ? ' @ '.$g->majorProgram->code : ''))->unique()->implode(', ') ?: 'none'],
            ['Major programmes', $user->isSuperAdmin() ? 'all (super admin)' : $this->describeLimit($limit)],
        ]);

        // What the Students page will show this account, and why some are hidden.
        $total = Student::query()->count();
        if ($limit === null) {
            $this->line("  Students page: all $total student(s).");

            return;
        }
        $visible = Student::query()->whereHas('program', fn ($q) => $q->whereIn('major_program_id', $limit))->count();
        $noMajor = Student::query()->whereHas('program', fn ($q) => $q->whereNull('major_program_id'))->count();
        $noProgramme = Student::query()->whereNull('program_id')->count();
        $this->line("  Students page: $visible of $total student(s).");
        if ($noMajor > 0) {
            $this->warn("  $noMajor student(s) are in programmes with no major programme, so this account cannot see them. Fix: php artisan qhub:admin --assign-programmes=CODE");
        }
        if ($noProgramme > 0) {
            $this->warn("  $noProgramme student(s) have no programme, so this account cannot see them. Fix: set their programme (Students page, as a super admin or an unlimited admin).");
        }
    }

    private function listAdmins(): void
    {
        $rows = UserRole::query()->with(['role', 'majorProgram', 'user'])->get()
            ->filter(fn ($g) => $g->role !== null && ! in_array(strtolower($g->role->name), ['student', 'applicant'], true) && $g->user !== null)
            ->groupBy('user_id')
            ->map(function (Collection $grants) {
                $u = $grants->first()->user;

                return [
                    $u->id,
                    trim("$u->first_name $u->last_name"),
                    $u->email,
                    $grants->pluck('role.name')->unique()->implode(', '),
                    $u->isSuperAdmin() ? 'all (super admin)' : $this->describeLimit($this->currentLimit($u)),
                    $u->is_active ? 'yes' : 'no',
                ];
            })->values()->all();

        $this->table(['Id', 'Name', 'Email', 'Roles', 'Major programmes', 'Active'], $rows);
    }

    private function assignProgrammes(string $key, bool $dry): int
    {
        $majorId = $this->majorId($key);
        if ($majorId === null) {
            $this->error("No major programme \"$key\".");

            return self::FAILURE;
        }
        $orphans = DB::table('programs')->whereNull('major_program_id')->orderBy('name')->get(['id', 'name']);
        if ($orphans->isEmpty()) {
            $this->info('Every programme already has a major programme.');

            return self::SUCCESS;
        }
        $this->line("Programmes with no major programme ({$orphans->count()}): ".$orphans->pluck('name')->implode(', '));
        if ($dry) {
            $this->warn('Dry run: nothing was saved.');

            return self::SUCCESS;
        }
        DB::table('programs')->whereNull('major_program_id')->update(['major_program_id' => $majorId]);
        $this->info("Set major programme {$this->describeLimit([$majorId])} on {$orphans->count()} programme(s).");
        Log::info('qhub:admin assigned programmes to a major programme', ['majorProgramId' => $majorId, 'programIds' => $orphans->pluck('id')->all()]);

        return self::SUCCESS;
    }
}
