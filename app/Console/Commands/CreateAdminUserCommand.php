<?php

namespace App\Console\Commands;

use App\Models\Auth\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Bootstraps (or repairs) an admin-type account out-of-band. The Auth API
 * surface intentionally has no "become admin" endpoint (auth_README.md never
 * defines one — role assignment is always POST /auth/users/:userId/roles,
 * which itself requires an existing admin), so the very first admin has to
 * be created this way. Idempotent by design: re-running it against the same
 * email+username resets that account's password and role set to whatever
 * was just passed in, instead of failing on "already taken" — this is what
 * lets a one-off CI workflow safely re-run to repair an account that was
 * bootstrapped with a bad password (e.g. a secret mangled by shell
 * interpolation) without needing separate delete/recreate steps.
 */
class CreateAdminUserCommand extends Command
{
    protected $signature = 'qhub:create-admin {email} {username} {password? : The password; prefer --password-env so it never appears in the process list} {--password-env= : Read the password from this environment variable (e.g. BOOTSTRAP_PASSWORD)} {--roles=admin : Comma-separated role names to attach, or "all" for every role in the roles table} {--first-name= : First name to set on the account} {--last-name= : Last name to set on the account}';

    protected $description = 'Create or repair an admin (or multi-role) user out-of-band — the API has no public admin-registration endpoint.';

    public function handle(): int
    {
        $email = $this->argument('email');
        $username = $this->argument('username');
        // From an env var when asked (CI/deploy): the value never goes through
        // the shell's argument parsing, so a password starting with "-" or
        // holding quotes/$ is taken exactly as saved.
        $passwordEnv = $this->option('password-env');
        $password = $passwordEnv !== null ? (string) getenv($passwordEnv) : (string) $this->argument('password');
        if ($password === '') {
            $this->error($passwordEnv !== null
                ? "The environment variable $passwordEnv is empty or not set - nothing was changed. Check the secret name."
                : 'No password given - nothing was changed.');

            return self::FAILURE;
        }
        $firstName = $this->option('first-name');
        $lastName = $this->option('last-name');

        // An existing row matching both identifiers exactly is "this same
        // bootstrap account, run again" — safe to update. A match on only
        // one identifier means it collides with a *different* account, which
        // stays a hard failure.
        $existing = User::query()->where('email', $email)->orWhere('username', $username)->first();
        $isRepair = $existing !== null && $existing->email === $email && $existing->username === $username;

        if ($existing !== null && ! $isRepair) {
            $this->error('The email or username is already taken by a different account.');

            return self::FAILURE;
        }

        $validator = Validator::make(
            compact('email', 'username', 'password'),
            [
                'email' => array_filter(['required', 'string', 'email', 'max:255', $isRepair ? null : 'unique:users,email']),
                'username' => array_filter(['required', 'string', 'max:100', $isRepair ? null : 'unique:users,username']),
                'password' => ['required', 'string', 'min:8'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $roles = $this->option('roles') === 'all'
            ? Role::query()->get()
            : Role::query()->whereIn('name', array_map('trim', explode(',', $this->option('roles'))))->get();

        if ($roles->isEmpty()) {
            $this->error('None of the requested roles exist. Seed roles first (see SETUP.md).');

            return self::FAILURE;
        }

        $mustReset = \Illuminate\Support\Facades\Schema::hasColumn('users', 'must_reset_password');
        DB::transaction(function () use ($email, $username, $password, $roles, $firstName, $lastName, $mustReset): void {
            $user = User::query()->updateOrCreate(
                ['email' => $email],
                array_filter([
                    'username' => $username,
                    'password_hash' => Hash::make($password),
                    'is_active' => true,
                    'is_verified' => true,
                    // A bootstrapped password is the one the operator chose:
                    // no forced change on first login.
                    'must_reset_password' => $mustReset ? false : null,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ], static fn($value): bool => $value !== null)
            );

            // sync(), not attach() — makes the role set match --roles exactly
            // on every run, including repairs, not just additive on create.
            $user->roles()->sync($roles->pluck('id'));
        });

        // Prove the account can log in with exactly this password, the way
        // POST /auth/login checks it (email or username, then Hash::check).
        $saved = User::query()->where('email', $email)->first();
        if ($saved === null || ! Hash::check($password, (string) $saved->password_hash) || ! $saved->is_active) {
            $this->error('The account was saved but the password check failed. Nothing will log in with it; investigate before retrying.');

            return self::FAILURE;
        }
        $this->info(sprintf('Login check passed for %s / %s (password length %d).', $email, $username, strlen($password)));

        $this->info(sprintf(
            'User "%s" %s with roles: %s.',
            $username,
            $isRepair ? 'updated' : 'created',
            $roles->pluck('name')->implode(', ')
        ));

        return self::SUCCESS;
    }
}
