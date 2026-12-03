<?php

namespace App\Modules\LegacyMigration\Reconcile;

use App\Modules\MoodleSync\Services\MoodleDbReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What Moodle knows about people (2026-11-26): their account, last login,
 * the courses they are enrolled in and each course's final grade. Read from
 * Moodle's database; a person is found by the portal's link, the account's
 * idnumber (the portal user id) or their email.
 */
class MoodleEvidenceSource
{
    public function __construct(private readonly MoodleDbReader $moodle) {}

    /**
     * @param  array<int, string|null>  $emails  portal user id => email
     * @return array<int, array{moodleUserId: int, lastAccess: string|null, courses: list<array{moodleCourseId: int, name: string, grade: float|null, enrolledAt: string|null}>}>
     */
    public function forUsers(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $linked = DB::table('moodle_sync_users')->whereIn('user_id', array_keys($emails))->whereNotNull('moodle_user_id')
            ->pluck('moodle_user_id', 'user_id')->map(fn ($v) => (int) $v)->all();
        $byEmail = array_flip(array_filter(array_map(fn ($e) => $e !== null ? Str::lower($e) : null, $emails)));

        $accounts = [];
        foreach (array_chunk(array_keys($emails), 500) as $ids) {
            $mails = array_values(array_filter(array_map(fn ($id) => $emails[$id] !== null ? Str::lower((string) $emails[$id]) : null, $ids)));
            $rows = $this->moodle->table('user')->where('deleted', 0)
                ->where(fn ($q) => $q->whereIn('idnumber', array_map('strval', $ids))
                    ->when($mails !== [], fn ($w) => $w->orWhereIn(DB::raw('LOWER(email)'), $mails))
                    ->orWhereIn('id', array_values(array_intersect_key($linked, array_flip($ids)))))
                ->get(['id', 'idnumber', 'email', 'lastaccess']);
            foreach ($rows as $r) {
                $userId = isset($emails[(int) $r->idnumber]) ? (int) $r->idnumber
                    : (array_search((int) $r->id, $linked, true) ?: ($byEmail[Str::lower((string) $r->email)] ?? null));
                if ($userId === null || $userId === false) {
                    continue;
                }
                // The portal's own link wins over a look-alike account.
                if (isset($accounts[$userId]) && ($linked[$userId] ?? null) !== (int) $r->id) {
                    continue;
                }
                $accounts[$userId] = ['moodleUserId' => (int) $r->id, 'lastAccess' => (int) $r->lastaccess > 0 ? Carbon::createFromTimestamp((int) $r->lastaccess)->toIso8601String() : null, 'courses' => []];
            }
        }
        if ($accounts === []) {
            return [];
        }

        $byMoodleUser = [];
        foreach ($accounts as $userId => $a) {
            $byMoodleUser[$a['moodleUserId']] = $userId;
        }
        foreach (array_chunk(array_keys($byMoodleUser), 500) as $mids) {
            $enrolled = $this->moodle->table('user_enrolments as ue')->join('enrol as e', 'e.id', '=', 'ue.enrolid')
                ->join('course as c', 'c.id', '=', 'e.courseid')->whereIn('ue.userid', $mids)
                ->get(['ue.userid', 'c.id as courseid', 'c.fullname', 'c.shortname', 'ue.timestart', 'ue.timecreated']);
            $grades = $this->moodle->table('grade_grades as gg')->join('grade_items as gi', 'gi.id', '=', 'gg.itemid')
                ->where('gi.itemtype', 'course')->whereIn('gg.userid', $mids)->whereNotNull('gg.finalgrade')
                ->get(['gg.userid', 'gi.courseid', 'gg.finalgrade']);
            $g = [];
            foreach ($grades as $row) {
                $g[$row->userid.':'.$row->courseid] = round((float) $row->finalgrade, 2);
            }
            foreach ($enrolled as $row) {
                $userId = $byMoodleUser[(int) $row->userid];
                $accounts[$userId]['courses'][(int) $row->courseid] = [
                    'moodleCourseId' => (int) $row->courseid,
                    'name' => (string) ($row->shortname ?: $row->fullname),
                    'grade' => $g[$row->userid.':'.$row->courseid] ?? null,
                    // When they were enrolled: places the course in a session (2026-11-26).
                    'enrolledAt' => ($t = (int) $row->timestart ?: (int) $row->timecreated) > 0 ? Carbon::createFromTimestamp($t)->toIso8601String() : null,
                ];
            }
        }
        foreach ($accounts as &$a) {
            $a['courses'] = array_values($a['courses']);
        }

        return $accounts;
    }
}
