<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One LMS user's action from the terminal, with the full result
 * (2026-11-13: a TUTOR and a STUDENT row "did not go through" and the
 * browser result was not at hand). Same code as Upload actions.
 *
 *   php artisan qhub:lms-user gregory.chinweuba@esut.edu.ng                  (show the state)
 *   php artisan qhub:lms-user gregory.chinweuba@esut.edu.ng --action=TUTOR   (preview)
 *   php artisan qhub:lms-user gregory.chinweuba@esut.edu.ng --action=TUTOR --apply
 *   php artisan qhub:lms-user gift.ejilefu92@gmail.com --action=STUDENT --programme=economics --level=100 --apply
 *   php artisan qhub:lms-user gregory.chinweuba@esut.edu.ng --lms-id=140 --action=DELETE
 */
class LmsUserActionCommand extends Command
{
    protected $signature = 'qhub:lms-user
        {email : the LMS user\'s email (or LMS username)}
        {--action= : VALID, STUDENT, TUTOR, LINK, MIGRATE, DELETE or NONE; omit to only show the state}
        {--portal-email= : for LINK / STUDENT: the portal email to use}
        {--programme= : for STUDENT: programme code or name}
        {--level= : for STUDENT: e.g. 100}
        {--lms-id= : which LMS account, when several have this email}
        {--apply : do it (default: preview only)}
        {--actor= : the admin doing it (email); default the first super admin}';

    protected $description = 'Show an LMS user\'s link state, or preview/apply an Upload-actions action for them';

    public function handle(MoodleDbReader $moodle, MoodleSyncService $sync): int
    {
        $key = strtolower(trim((string) $this->argument('email')));
        $all = $moodle->table('user')->where('deleted', 0)
            ->where(fn ($q) => $q->whereRaw('LOWER(TRIM(email)) = ?', [$key])->orWhereRaw('LOWER(username) = ?', [$key]))
            ->orderBy('id')->get(['id', 'username', 'email', 'firstname', 'lastname', 'suspended']);
        if ($all->isEmpty()) {
            $this->error("No LMS user with the email or username $key.");

            return self::FAILURE;
        }
        // Every LMS account with this email (duplicates happen).
        foreach ($all as $u) {
            $link = DB::table('moodle_sync_users')->where('moodle_user_id', $u->id)->first();
            $this->info("LMS user #{$u->id}: {$u->firstname} {$u->lastname}, username {$u->username}, email {$u->email}".($u->suspended ? ' (SUSPENDED)' : ''));
            $this->line('  LMS link: '.($link ? "portal account #{$link->user_id}, role {$link->moodle_role}, {$link->sync_status}" : 'not linked'));
        }
        $mu = $this->option('lms-id') !== null ? $all->firstWhere('id', (int) $this->option('lms-id')) : $all->first();
        if ($mu === null) {
            $this->error('--lms-id is not one of the accounts above.');

            return self::FAILURE;
        }
        $portal = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim((string) $mu->email))])->first();
        if ($portal !== null) {
            $roles = $portal->roles()->pluck('name')->implode(', ') ?: 'none';
            $own = DB::table('moodle_sync_users')->where('user_id', $portal->id)->first();
            $this->line("  Portal account #{$portal->id} ({$portal->email}): roles $roles; tutor profile: "
                .(DB::table('lecturers')->where('user_id', $portal->id)->exists() ? 'yes' : 'no')
                .'; student record: '.(DB::table('students')->where('user_id', $portal->id)->exists() ? 'yes' : 'no')
                .'; its LMS link: '.($own ? "LMS user #{$own->moodle_user_id}" : 'none')
                .($portal->deleted_at ? '; DELETED' : ''));
        } else {
            $this->line('  No portal account with this email.');
        }

        if ($this->option('action') === null) {
            return self::SUCCESS;
        }
        if ($all->count() > 1 && $this->option('lms-id') === null) {
            $this->error('Several LMS accounts have this email: say which one with --lms-id=<id>.');

            return self::FAILURE;
        }

        $actor = $this->option('actor')
            ? User::query()->where('email', $this->option('actor'))->first()
            : User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->orderBy('id')->first();
        if ($actor === null) {
            $this->error('No admin to act as (use --actor=email).');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $result = $sync->applyUserActions([[
            'moodleUserId' => (int) $mu->id,
            'action' => (string) $this->option('action'),
            'portalEmail' => $this->option('portal-email'),
            'programme' => $this->option('programme'),
            'level' => $this->option('level'),
        ]], $apply, $actor);

        foreach ($result['rows'] as $r) {
            $this->line(($apply ? 'Result' : 'Preview').": {$r['action']} -> {$r['status']}: {$r['message']}");
        }
        if ($result['migrationRun'] !== null) {
            $this->line("Migration run #{$result['migrationRun']['id']} started.");
        }

        return self::SUCCESS;
    }
}
