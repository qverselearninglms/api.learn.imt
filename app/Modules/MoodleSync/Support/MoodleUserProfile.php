<?php

namespace App\Modules\MoodleSync\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything known about a Moodle user the pull did not link
 * (2026-11-12): where their records live (Moodle, this portal, the old
 * portal), whether they were admitted, whether they have paid everything,
 * and the overall state of the account.
 *
 * Matched by email, and by Moodle username against reg/matric numbers and
 * portal usernames (Moodle usernames are usually the reg number). All lookups
 * are batched per pull; the old portal is optional.
 */
final class MoodleUserProfile
{
    /** @var array<string, list<object>> lower-cased email or username => portal users */
    private array $portalUsers = [];

    /** @var array<int, list<string>> */
    private array $rolesByUser = [];

    /** @var array<int, object> */
    private array $studentByUser = [];

    /** @var array<int, object> latest application per user */
    private array $applicationByUser = [];

    /** @var array<int, list<object>> */
    private array $invoicesByUser = [];

    /** @var array<int, object> portal user id => its LMS link (moodle_sync_users) */
    private array $linkByUser = [];

    /** @var array<int, object> LMS user id => its LMS link (moodle_sync_users) */
    private array $linkByMoodleUser = [];

    /** @var array<int, true> portal users with a tutor profile (lecturers) */
    private array $tutorProfile = [];

    /** @var array<string, list<object>> lower-cased email or upper reg number => old users rows */
    private array $legacyUsers = [];

    /** @var array<string, list<object>> lower-cased email or upper reg number => old application_payments rows */
    private array $legacyApplications = [];

    private ?string $legacyDatabase = null;

    /** @param iterable<object> $moodleUsers rows with username and email */
    public function __construct(iterable $moodleUsers)
    {
        $emails = [];
        $usernames = [];
        foreach ($moodleUsers as $u) {
            $emails[] = Str::lower(trim((string) $u->email));
            $usernames[] = Str::lower(trim((string) $u->username));
        }
        $emails = array_values(array_unique(array_filter($emails)));
        $usernames = array_values(array_unique(array_filter($usernames)));

        $this->loadPortal($emails, $usernames);
        $moodleIds = [];
        foreach ($moodleUsers as $u) {
            $moodleIds[] = (int) $u->id;
        }
        foreach (array_chunk($moodleIds, 500) as $chunk) {
            foreach (DB::table('moodle_sync_users')->whereIn('moodle_user_id', $chunk)->get(['user_id', 'moodle_user_id', 'moodle_role', 'sync_status']) as $l) {
                $this->linkByMoodleUser[(int) $l->moodle_user_id] = $l;
            }
        }
        $this->loadLegacy($emails, $usernames);
    }

    /**
     * @return array{
     *   recordsIn: list<array{system: string, table: string, id: int|string, detail: string}>,
     *   admission: array{status: string, detail: string},
     *   payments: array{status: string, detail: string},
     *   account: array{status: string, summary: string}
     * }
     */
    public function for(object $moodleUser, ?string $moodleRole): array
    {
        $email = Str::lower(trim((string) $moodleUser->email));
        $username = Str::lower(trim((string) $moodleUser->username));

        $portal = $this->unique(array_merge($this->portalUsers[$email] ?? [], $this->portalUsers[$username] ?? []));
        $oldUsers = $this->unique(array_merge($this->legacyUsers[$email] ?? [], $this->legacyUsers[Str::upper($username)] ?? []));
        $oldApps = $this->unique(array_merge($this->legacyApplications[$email] ?? [], $this->legacyApplications[Str::upper($username)] ?? []));

        $records = [[
            'system' => 'moodle',
            'table' => 'user',
            'id' => (int) $moodleUser->id,
            'detail' => "Moodle user {$moodleUser->username} ({$moodleUser->email}), role ".($moodleRole ?? 'none'),
        ]];
        // How this LMS account and these portal accounts are linked
        // (2026-11-13: a TUTOR row stayed skipped with no way to see why).
        $byMoodle = $this->linkByMoodleUser[(int) $moodleUser->id] ?? null;
        $records[] = ['system' => 'portal', 'table' => 'moodle_sync_users', 'id' => (int) $moodleUser->id, 'detail' => $byMoodle === null
            ? 'This LMS account is not linked to any portal account.'
            : "This LMS account is linked to portal account #{$byMoodle->user_id} (LMS role {$byMoodle->moodle_role}, {$byMoodle->sync_status})."];
        foreach ($portal as $p) {
            $roles = $this->rolesByUser[$p->id] ?? [];
            $link = $this->linkByUser[(int) $p->id] ?? null;
            $linkText = $link === null ? 'not linked to the LMS' : ((int) $link->moodle_user_id === (int) $moodleUser->id ? 'linked to this LMS account' : "linked to ANOTHER LMS account (#{$link->moodle_user_id}, {$link->sync_status})");
            $records[] = ['system' => 'portal', 'table' => 'users', 'id' => (int) $p->id, 'detail' => "Portal account {$p->username} ({$p->email}), roles: ".($roles === [] ? 'none' : implode(', ', $roles)).($p->is_active ? '' : ', INACTIVE').(isset($this->tutorProfile[(int) $p->id]) ? ', has a tutor profile' : '').", $linkText"];
            if (isset($this->studentByUser[$p->id])) {
                $s = $this->studentByUser[$p->id];
                $records[] = ['system' => 'portal', 'table' => 'students', 'id' => (int) $s->id, 'detail' => "Student record, matric {$s->matric_number}, status {$s->status}"];
            }
            if (isset($this->applicationByUser[$p->id])) {
                $a = $this->applicationByUser[$p->id];
                $records[] = ['system' => 'portal', 'table' => 'admission_applications', 'id' => (int) $a->id, 'detail' => "Application {$a->application_number}, status {$a->status}"];
            }
        }
        foreach ($oldUsers as $o) {
            $records[] = ['system' => 'old_portal', 'table' => 'users', 'id' => $o->id, 'detail' => 'Old portal user'.$this->fields($o, ['role' => 'role', 'reg_number' => 'reg number', 'status' => 'status', 'email' => 'email'])];
        }
        foreach ($oldApps as $o) {
            $records[] = ['system' => 'old_portal', 'table' => 'application_payments', 'id' => $o->id, 'detail' => 'Old portal application'.$this->fields($o, ['reg_number' => 'reg number', 'admission_status' => 'admission', 'status' => 'status', 'email' => 'email'])];
        }
        foreach ($records as &$r) {
            if ($r['system'] === 'old_portal' && $this->legacyDatabase !== null) {
                $r['table'] = $this->legacyDatabase.'.'.$r['table'];
            }
        }
        unset($r);

        $student = null;
        $application = null;
        $invoices = [];
        foreach ($portal as $p) {
            $student ??= $this->studentByUser[$p->id] ?? null;
            $application ??= $this->applicationByUser[$p->id] ?? null;
            $invoices = array_merge($invoices, $this->invoicesByUser[$p->id] ?? []);
        }

        $isStaff = in_array($moodleRole, ['editingteacher', 'teacher', 'manager'], true) && $student === null && $oldApps === []
            && ! collect($oldUsers)->contains(fn ($o) => Str::upper((string) ($o->role ?? '')) === 'STUDENT');

        $admission = $isStaff ? ['status' => 'NOT_APPLICABLE', 'detail' => 'Staff/tutor in Moodle; no admission record.'] : self::admission($student, $application, $oldUsers, $oldApps);
        $payments = $isStaff ? ['status' => 'NOT_APPLICABLE', 'detail' => 'Staff/tutor in Moodle; no fees.'] : self::payments($invoices, $oldApps);

        return [
            'recordsIn' => $records,
            'admission' => $admission,
            'payments' => $payments,
            'account' => self::account($portal, $student, $oldUsers, $oldApps, $this->rolesByUser, $moodleRole, $email),
        ];
    }

    /**
     * @param  list<object>  $oldUsers
     * @param  list<object>  $oldApps
     * @return array{status: string, detail: string}
     */
    public static function admission(?object $student, ?object $application, array $oldUsers, array $oldApps): array
    {
        if ($student !== null) {
            return ['status' => 'ADMITTED', 'detail' => "Student in the portal (matric {$student->matric_number})."];
        }
        if ($application !== null) {
            return match (Str::lower((string) $application->status)) {
                'approved', 'admitted' => ['status' => 'ADMITTED', 'detail' => "Admitted on portal application {$application->application_number}, but not promoted to a student yet."],
                'denied', 'rejected' => ['status' => 'NOT_ADMITTED', 'detail' => "Portal application {$application->application_number} was turned down."],
                default => ['status' => 'PENDING', 'detail' => "Portal application {$application->application_number} is {$application->status}."],
            };
        }
        foreach ($oldApps as $a) {
            if (trim((string) ($a->reg_number ?? '')) !== '') {
                return ['status' => 'ADMITTED', 'detail' => "Admitted in the old portal (reg number {$a->reg_number}); not imported yet."];
            }
        }
        foreach ($oldUsers as $u) {
            if (Str::upper((string) ($u->role ?? '')) === 'STUDENT') {
                return ['status' => 'ADMITTED', 'detail' => 'Student in the old portal'.(! empty($u->reg_number) ? " (reg number {$u->reg_number})" : '').'; not imported yet.'];
            }
        }
        foreach ($oldApps as $a) {
            $s = Str::upper(trim((string) ($a->admission_status ?? '')));

            return match ($s) {
                'ADMITTED' => ['status' => 'ADMITTED', 'detail' => 'Admitted in the old portal (no reg number yet); not imported yet.'],
                'REJECTED', 'DENIED', 'NOT_ADMITTED' => ['status' => 'NOT_ADMITTED', 'detail' => 'Not admitted in the old portal.'],
                default => ['status' => 'PENDING', 'detail' => 'Applied in the old portal, admission '.($s === '' ? 'not decided' : Str::lower($s)).'.'],
            };
        }

        return ['status' => 'NO_RECORD', 'detail' => 'No application or student record in the portal or the old portal.'];
    }

    /**
     * Portal invoices win (they are what the app bills with); otherwise the
     * old portal's payment flags.
     *
     * @param  list<object>  $invoices
     * @param  list<object>  $oldApps
     * @return array{status: string, detail: string}
     */
    public static function payments(array $invoices, array $oldApps): array
    {
        $live = array_values(array_filter($invoices, fn ($i) => ! in_array(Str::upper((string) $i->status), ['CANCELLED', 'WAIVED'], true)));
        if ($live !== []) {
            $owed = 0.0;
            $open = 0;
            foreach ($live as $i) {
                if (Str::upper((string) $i->status) !== 'PAID') {
                    $open++;
                    $owed += max(0, (float) $i->amount - (float) ($i->amount_paid ?? 0));
                }
            }

            return $open === 0
                ? ['status' => 'ALL_PAID', 'detail' => count($live).' portal invoice(s), all paid.']
                : ['status' => 'OUTSTANDING', 'detail' => "$open of ".count($live).' portal invoice(s) not fully paid; ₦'.number_format($owed, 2).' owed.'];
        }

        foreach ($oldApps as $a) {
            $parts = [];
            $unpaid = false;
            foreach (['application_payment_status' => 'Application', 'acceptance_fee_payment_status' => 'Acceptance', 'tuition_payment_status' => 'Tuition'] as $col => $label) {
                if (! property_exists($a, $col)) {
                    continue;
                }
                $state = self::flag($a->{$col});
                $unpaid = $unpaid || $state !== 'paid';
                $parts[] = "$label: $state".($col === 'tuition_payment_status' && (float) ($a->tuition_amount_paid ?? 0) > 0 ? ' (₦'.number_format((float) $a->tuition_amount_paid, 2).' paid)' : '');
            }
            if ($parts !== []) {
                return ['status' => $unpaid ? 'OUTSTANDING' : 'ALL_PAID', 'detail' => 'Old portal: '.implode(', ', $parts).'.'];
            }
        }

        return ['status' => 'NONE_RECORDED', 'detail' => 'No invoices in the portal and no payment record in the old portal.'];
    }

    private static function flag(mixed $v): string
    {
        return match (Str::upper(trim((string) $v))) {
            'FULLY_PAID', 'PAID', '1', 'TRUE' => 'paid',
            'PART_PAID', 'PARTIAL', 'PARTIALLY_PAID' => 'part-paid',
            '' => 'not paid',
            default => 'not paid',
        };
    }

    /**
     * @param  list<object>  $portal
     * @param  list<object>  $oldUsers
     * @param  list<object>  $oldApps
     * @param  array<int, list<string>>  $rolesByUser
     * @return array{status: string, summary: string}
     */
    public static function account(array $portal, ?object $student, array $oldUsers, array $oldApps, array $rolesByUser, ?string $moodleRole, string $moodleEmail = ''): array
    {
        $inOld = $oldUsers !== [] || $oldApps !== [];
        if ($portal !== []) {
            $p = $portal[0];
            $roles = $rolesByUser[$p->id] ?? [];
            $state = $p->is_active ? 'active' : 'inactive (cannot log in)';
            $why = Str::lower((string) $p->email) === Str::lower($moodleEmail)
                ? ($moodleRole === null ? 'Same email as Moodle; not linked because the Moodle user has no course role.' : 'Same email as Moodle.')
                : "Found by username; its email ({$p->email}) differs from Moodle's, so it is not linked.";
            if ($student !== null) {
                return ['status' => 'PORTAL_STUDENT', 'summary' => "Portal student, $state, student status {$student->status}. $why"];
            }

            return ['status' => 'PORTAL_ACCOUNT', 'summary' => 'Portal account ('.($roles === [] ? 'no role' : implode(', ', $roles)).", $state). $why"];
        }
        if ($inOld) {
            return ['status' => 'OLD_PORTAL_ONLY', 'summary' => 'In Moodle and the old portal only: the legacy migration has not imported this person yet.'];
        }

        return ['status' => 'MOODLE_ONLY', 'summary' => $moodleRole === null
            ? 'Only in Moodle, with no course role: likely a guest, test or Moodle-only account.'
            : 'Only in Moodle: no portal or old-portal record by email or username.'];
    }

    /** @param list<string> $emails @param list<string> $usernames */
    private function loadPortal(array $emails, array $usernames): void
    {
        $users = collect();
        foreach (array_chunk($emails, 500) as $chunk) {
            $users = $users->merge(DB::table('users')->whereIn(DB::raw('LOWER(email)'), $chunk)->get(['id', 'email', 'username', 'is_active']));
        }
        foreach (array_chunk($usernames, 500) as $chunk) {
            $users = $users->merge(DB::table('users')->whereIn(DB::raw('LOWER(username)'), $chunk)->get(['id', 'email', 'username', 'is_active']));
        }
        $users = $users->unique('id');
        foreach ($users as $u) {
            $this->portalUsers[Str::lower((string) $u->email)][] = $u;
            $this->portalUsers[Str::lower((string) $u->username)][] = $u;
        }
        $ids = $users->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        foreach (DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->whereIn('ur.user_id', $ids)->get(['ur.user_id', 'r.name']) as $r) {
            $this->rolesByUser[$r->user_id][] = $r->name;
        }
        $this->rolesByUser = array_map(fn ($r) => array_values(array_unique($r)), $this->rolesByUser);
        foreach (DB::table('students')->whereIn('user_id', $ids)->get(['id', 'user_id', 'matric_number', 'status']) as $s) {
            $this->studentByUser[$s->user_id] = $s;
        }
        foreach (DB::table('admission_applications')->whereIn('user_id', $ids)->orderBy('id')->get(['id', 'user_id', 'application_number', 'status']) as $a) {
            $this->applicationByUser[$a->user_id] = $a;
        }
        foreach (DB::table('moodle_sync_users')->whereIn('user_id', $ids)->get(['user_id', 'moodle_user_id', 'moodle_role', 'sync_status']) as $l) {
            $this->linkByUser[(int) $l->user_id] = $l;
        }
        foreach (DB::table('lecturers')->whereIn('user_id', $ids)->pluck('user_id') as $uid) {
            $this->tutorProfile[(int) $uid] = true;
        }
        foreach (DB::table('invoices')->whereIn('user_id', $ids)->get(['user_id', 'amount', 'amount_paid', 'status']) as $i) {
            $this->invoicesByUser[$i->user_id][] = $i;
        }
    }

    /** @param list<string> $emails @param list<string> $usernames */
    private function loadLegacy(array $emails, array $usernames): void
    {
        try {
            $legacy = DB::connection(config('legacy_migration.connection', 'legacy'));
            $this->legacyDatabase = $legacy->getDatabaseName() ?: null;
            $regs = array_map(fn ($u) => Str::upper($u), $usernames);
            $this->legacyUsers = $this->loadLegacyTable($legacy, 'users', ['id', 'email', 'reg_number', 'role', 'status'], $emails, $regs);
            $this->legacyApplications = $this->loadLegacyTable($legacy, 'application_payments', ['id', 'email', 'reg_number', 'admission_status', 'status', 'application_payment_status', 'acceptance_fee_payment_status', 'tuition_payment_status', 'tuition_amount_paid'], $emails, $regs);
        } catch (Throwable) {
            // No old portal database here: profiles show portal and Moodle only.
            $this->legacyDatabase = null;
        }
    }

    /**
     * @param  list<string>  $wanted
     * @param  list<string>  $emails
     * @param  list<string>  $regs
     * @return array<string, list<object>>
     */
    private function loadLegacyTable(ConnectionInterface $legacy, string $table, array $wanted, array $emails, array $regs): array
    {
        $schema = $legacy->getSchemaBuilder();
        if (! $schema->hasTable($table)) {
            return [];
        }
        $columns = array_values(array_intersect($wanted, $schema->getColumnListing($table)));
        if (! in_array('id', $columns, true)) {
            return [];
        }
        $hasEmail = in_array('email', $columns, true);
        $hasReg = in_array('reg_number', $columns, true);
        $softDeletes = $schema->hasColumn($table, 'deleted_at');

        /** @var Collection<int, object> $rows */
        $rows = collect();
        $base = fn () => $legacy->table($table)->when($softDeletes, fn ($q) => $q->whereNull('deleted_at'));
        if ($hasEmail) {
            foreach (array_chunk($emails, 500) as $chunk) {
                $rows = $rows->merge($base()->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->get($columns));
            }
        }
        if ($hasReg) {
            foreach (array_chunk($regs, 500) as $chunk) {
                $rows = $rows->merge($base()->whereIn(DB::raw('UPPER(TRIM(reg_number))'), $chunk)->get($columns));
            }
        }

        $byKey = [];
        foreach ($rows->unique('id') as $r) {
            if ($hasEmail && trim((string) $r->email) !== '') {
                $byKey[Str::lower(trim((string) $r->email))][] = $r;
            }
            if ($hasReg && trim((string) $r->reg_number) !== '') {
                $byKey[Str::upper(trim((string) $r->reg_number))][] = $r;
            }
        }

        return $byKey;
    }

    /**
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function unique(array $rows): array
    {
        $seen = [];

        return array_values(array_filter($rows, function ($r) use (&$seen) {
            if (isset($seen[$r->id])) {
                return false;
            }

            return $seen[$r->id] = true;
        }));
    }

    /** @param array<string, string> $labels */
    private function fields(object $row, array $labels): string
    {
        $parts = [];
        foreach ($labels as $col => $label) {
            if (isset($row->{$col}) && trim((string) $row->{$col}) !== '') {
                $parts[] = "$label {$row->{$col}}";
            }
        }

        return $parts === [] ? '' : ': '.implode(', ', $parts);
    }
}
