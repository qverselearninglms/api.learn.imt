<?php

namespace App\Console\Commands;

use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleSiteRoleService;
use Illuminate\Console\Command;

/**
 * Daily (2026-11-27): every admin and super admin with a Moodle account gets
 * their Moodle roles (super admin: site administrator; admin: Manager) and
 * is enrolled as Manager in every Moodle course, including new ones.
 */
class SyncAdminMoodleAccess extends Command
{
    protected $signature = 'moodle:sync-admin-access';

    protected $description = 'Give admins and super admins their Moodle roles and Manager in every Moodle course';

    public function handle(MoodleSiteRoleService $roles): int
    {
        $users = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', MoodleSiteRoleService::PORTAL_ADMIN_ROLES))
            ->whereIn('id', MoodleSyncUser::query()->whereNotNull('moodle_user_id')->select('user_id'))
            ->get();

        foreach ($users as $user) {
            $warnings = $roles->grant($user);
            $r = $roles->enrolInAllCourses($user);
            $this->line("{$user->email}: {$r['enrolled']} course(s) enrolled, {$r['failed']} failed.");
            foreach (array_merge($warnings, $r['warnings']) as $w) {
                $this->warn("  $w");
            }
        }
        $this->info($users->count().' admin(s) checked.');

        return self::SUCCESS;
    }
}
