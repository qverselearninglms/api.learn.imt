<?php

namespace App\Modules\ExamClearance\Services;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\ExamClearance\Models\ExamClearanceLmsGroup;
use App\Modules\ExamClearance\Support\ExamActivityAvailability as Availability;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\Progression\Exceptions\ProgressionException;
use Illuminate\Support\Collection;
use Throwable;

/**
 * LMS exam activities (API_CONTRACTS.md §7): which quiz/assignment
 * activities of each offering's Moodle course are restricted to its
 * "Exam cleared" group, and — when the local_qverseexamlock Moodle plugin
 * is installed — setting/removing that restriction from the app.
 *
 * Moodle is asked at most once per course per request
 * (core_course_get_contents); nothing is cached across requests. Reading
 * never throws for a Moodle problem: it lands on the offering's `error`.
 */
class ExamClearanceLmsActivityService
{
    public const CONTENTS_FUNCTION = 'core_course_get_contents';

    /** Module types listed in the checklist. */
    public const MODNAMES = ['quiz', 'assign'];

    /** restrict-all refuses (TOO_MANY_ACTIVITIES) above this many activities. */
    public const RESTRICT_ALL_CAP = 500;

    /** @var array<int, array{modules: list<array<string, mixed>>, cmids: list<int>, error: string|null}> per Moodle course id, this request only */
    private array $contents = [];

    public function __construct(
        private readonly MoodleApiClient $moodle,
        private readonly ExamClearanceLmsSyncService $lmsSync,
    ) {
    }

    /** The local_qverseexamlock plugin's function is on the token's service (site info, asked once per request). */
    public function pluginAvailable(): bool
    {
        return $this->moodle->examLockPluginAvailable();
    }

    /**
     * GET /exam-clearance/lms-activities payload (without lock_enabled, which the controller adds).
     *
     * @return array<string, mixed>
     */
    public function checklist(Semester $semester, ?int $majorProgramId, ?int $offeringId = null): array
    {
        $inspected = $this->inspect($semester, $majorProgramId, $offeringId);
        $rows = array_map(fn (array $i) => $i['row'], $inspected);

        $activities = array_merge(...array_map(fn (array $r) => $r['activities'], $rows ?: [['activities' => []]]));
        $count = fn (string $state) => count(array_filter($activities, fn (array $a) => $a['restriction_state'] === $state));

        // False when any mapped course's contents couldn't be read, or Moodle
        // left out an activity's availability (token lacks the capability).
        $contentsAvailable = $this->moodle->hasFunction(self::CONTENTS_FUNCTION) !== false
            && array_filter($inspected, fn (array $i) => $i['contents_error']) === []
            && $count(Availability::UNKNOWN) === 0;

        return [
            'plugin_available' => $this->pluginAvailable(),
            'contents_available' => $contentsAvailable,
            'moodle_base_url' => $this->baseUrl(),
            'summary' => [
                'courses' => count(array_unique(array_filter(array_map(fn (array $r) => $r['moodle_course_id'], $rows)))),
                'activities' => count($activities),
                'restricted' => $count(Availability::RESTRICTED),
                'not_restricted' => $count(Availability::NOT_RESTRICTED),
                'no_group_yet' => $count(Availability::NO_GROUP_YET),
                'unknown' => $count(Availability::UNKNOWN),
            ],
            'offerings' => $rows,
        ];
    }

    /**
     * POST /exam-clearance/lms-activities/restrict for one offering.
     *
     * @param list<int> $cmids
     * @return list<array{cmid: int, ok: bool, restriction_state: string, error: string|null}>
     */
    public function restrict(CourseOffering $offering, array $cmids, bool $restrict): array
    {
        $moodleCourseId = MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->value('moodle_course_id');
        if ($moodleCourseId === null) {
            throw ProgressionException::make('NO_MOODLE_COURSE', 'This offering has no Moodle course yet — push it from Moodle Sync first.');
        }

        $contents = $this->contentsFor((int) $moodleCourseId);
        if ($contents['error'] !== null) {
            throw ProgressionException::make('LMS_CONTENTS_UNAVAILABLE', $contents['error']);
        }

        $notInCourse = array_values(array_diff($cmids, $contents['cmids']));
        if ($notInCourse !== []) {
            throw ProgressionException::make('ACTIVITY_NOT_IN_COURSE', 'These activities are not in this offering\'s Moodle course: ' . implode(', ', $notInCourse) . '.', ['cmids' => $notInCourse]);
        }

        return $this->apply($this->groupFor($offering, $restrict), $cmids, $restrict);
    }

    /**
     * POST /exam-clearance/lms-activities/restrict-all — every NOT_RESTRICTED
     * (suggested, unless $onlySuggested is false) activity of the semester's
     * offerings in scope.
     *
     * @return array{total: int, offerings: list<array<string, mixed>>}
     */
    public function restrictAll(Semester $semester, ?int $majorProgramId, bool $onlySuggested): array
    {
        $targets = [];
        foreach ($this->inspect($semester, $majorProgramId) as $i) {
            $cmids = [];
            foreach ($i['row']['activities'] as $activity) {
                if ($activity['restriction_state'] === Availability::NOT_RESTRICTED && (! $onlySuggested || $activity['suggested_exam'])) {
                    $cmids[] = $activity['cmid'];
                }
            }
            if ($cmids !== []) {
                $targets[] = ['offering' => $i['offering'], 'row' => $i['row'], 'cmids' => $cmids];
            }
        }

        $total = array_sum(array_map(fn (array $t) => count($t['cmids']), $targets));
        if ($total > self::RESTRICT_ALL_CAP) {
            throw ProgressionException::make('TOO_MANY_ACTIVITIES', "{$total} activities would be changed; at most " . self::RESTRICT_ALL_CAP . ' can be done at once — narrow it to one major program or restrict course by course.', ['count' => $total, 'max' => self::RESTRICT_ALL_CAP]);
        }

        $offerings = [];
        foreach ($targets as $target) {
            $error = null;
            try {
                $results = $this->apply($this->groupFor($target['offering'], true), $target['cmids'], true);
            } catch (ProgressionException $e) {
                $error = $e->getMessage();
                $results = array_map(fn (int $cmid) => ['cmid' => $cmid, 'ok' => false, 'restriction_state' => Availability::NOT_RESTRICTED, 'error' => $error], $target['cmids']);
            }
            $offerings[] = [
                'offering_id' => $target['row']['offering_id'],
                'course_code' => $target['row']['course_code'],
                'moodle_course_id' => $target['row']['moodle_course_id'],
                'error' => $error,
                'results' => $results,
            ];
        }

        return ['total' => $total, 'offerings' => $offerings];
    }

    /**
     * @return list<array{offering: CourseOffering, row: array<string, mixed>, contents_error: bool}>
     */
    private function inspect(Semester $semester, ?int $majorProgramId, ?int $offeringId = null): array
    {
        /** @var Collection<int, CourseOffering> $offerings */
        $offerings = $this->lmsSync->offeringsInScope($semester, $majorProgramId);
        if ($offeringId !== null) {
            $offerings = $offerings->where('id', $offeringId)->values();
        }

        $ids = $offerings->pluck('id');
        $groups = ExamClearanceLmsGroup::query()->whereIn('course_offering_id', $ids)->get()->keyBy('course_offering_id');
        $moodleCourses = MoodleSyncCourse::query()->whereIn('course_offering_id', $ids)->pluck('moodle_course_id', 'course_offering_id');

        $out = [];
        foreach ($offerings as $offering) {
            $group = $groups->get($offering->id);
            $moodleCourseId = $moodleCourses->get($offering->id);
            $moodleCourseId = $moodleCourseId !== null ? (int) $moodleCourseId : null;
            $groupId = $group?->moodle_group_id !== null ? (int) $group->moodle_group_id : null;

            $row = [
                'offering_id' => $offering->id,
                'course_code' => $offering->course?->code,
                'course_title' => $offering->course?->title,
                'moodle_course_id' => $moodleCourseId,
                'moodle_group_id' => $groupId,
                'group_status' => $moodleCourseId === null ? 'MISSING' : ($group?->status ?? 'PENDING'),
                'error' => null,
                'activities' => [],
            ];

            $contentsError = false;
            if ($moodleCourseId === null) {
                $row['error'] = 'This offering has no Moodle course yet — push it from Moodle Sync first.';
            } else {
                $contents = $this->contentsFor($moodleCourseId);
                if ($contents['error'] !== null) {
                    $contentsError = true;
                    $row['error'] = $contents['error'];
                } else {
                    $row['activities'] = array_map(fn (array $m) => $this->activity($m, $groupId), $contents['modules']);
                    $unknown = count(array_filter($row['activities'], fn (array $a) => $a['restriction_state'] === Availability::UNKNOWN));
                    if ($unknown > 0) {
                        $row['error'] = "Moodle did not return the Restrict access settings of {$unknown} activit" . ($unknown === 1 ? 'y' : 'ies')
                            . ' — the LMS token\'s user needs moodle/course:manageactivities (or moodle/course:viewhiddenactivities) in this course, and Restrict access must be enabled on the site.';
                    } elseif ($group?->status === 'FAILED' && $group->error) {
                        $row['error'] = $group->error;
                    }
                }
            }

            $out[] = ['offering' => $offering, 'row' => $row, 'contents_error' => $contentsError];
        }

        return $out;
    }

    /** @param array<string, mixed> $module */
    private function activity(array $module, ?int $groupId): array
    {
        $cmid = (int) $module['id'];
        $name = (string) ($module['name'] ?? '');
        $modname = (string) ($module['modname'] ?? '');
        $known = array_key_exists('availability', $module);
        $availability = $known && is_string($module['availability']) ? $module['availability'] : null;
        $base = $this->baseUrl();

        return [
            'cmid' => $cmid,
            'modname' => $modname,
            'name' => $name,
            'section_name' => $module['section_name'] ?? null,
            'visible' => (bool) ($module['visible'] ?? true),
            'suggested_exam' => Availability::suggestedExam($modname, $name),
            'restriction_state' => Availability::state($availability, $groupId, $known),
            'edit_url' => $base !== null ? "{$base}/course/modedit.php?update={$cmid}#id_availabilityconditionsheader" : null,
        ];
    }

    /**
     * One core_course_get_contents call per Moodle course per request.
     *
     * @return array{modules: list<array<string, mixed>>, cmids: list<int>, error: string|null}
     */
    private function contentsFor(int $moodleCourseId): array
    {
        if (isset($this->contents[$moodleCourseId])) {
            return $this->contents[$moodleCourseId];
        }

        if ($this->moodle->hasFunction(self::CONTENTS_FUNCTION) === false) {
            return $this->contents[$moodleCourseId] = ['modules' => [], 'cmids' => [], 'error' => self::enableMessage(self::CONTENTS_FUNCTION)];
        }

        try {
            $sections = $this->moodle->getCourseContents($moodleCourseId);
        } catch (Throwable $e) {
            return $this->contents[$moodleCourseId] = ['modules' => [], 'cmids' => [], 'error' => self::explain($e->getMessage())];
        }

        $modules = [];
        $cmids = [];
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            foreach (is_array($section['modules'] ?? null) ? $section['modules'] : [] as $module) {
                if (! is_array($module) || ! isset($module['id']) || ! is_numeric($module['id'])) {
                    continue;
                }
                $cmids[] = (int) $module['id'];
                if (in_array($module['modname'] ?? null, self::MODNAMES, true)) {
                    $modules[] = $module + ['section_name' => isset($section['name']) ? html_entity_decode((string) $section['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null];
                }
            }
        }

        return $this->contents[$moodleCourseId] = ['modules' => $modules, 'cmids' => $cmids, 'error' => null];
    }

    /**
     * The offering's "Exam cleared" group id. Restricting needs a group whose
     * members are up to date (else cleared students would be locked out), so
     * one that is missing or not SYNCED is synced first via the existing
     * sync service. Removing a restriction needs no sync; null = no group.
     */
    private function groupFor(CourseOffering $offering, bool $restrict): ?int
    {
        $row = ExamClearanceLmsGroup::query()->where('course_offering_id', $offering->id)->first();
        if ($row?->moodle_group_id !== null && ($row->status === 'SYNCED' || ! $restrict)) {
            return (int) $row->moodle_group_id;
        }
        if (! $restrict) {
            return null;
        }

        $row = $this->lmsSync->syncOffering($offering);
        if ($row->status !== 'SYNCED' || $row->moodle_group_id === null) {
            throw ProgressionException::make('LMS_GROUP_SYNC_FAILED', 'The "Exam cleared" group could not be synced: ' . ($row->error ?? 'unknown error'));
        }

        return (int) $row->moodle_group_id;
    }

    /**
     * @param list<int> $cmids
     * @return list<array{cmid: int, ok: bool, restriction_state: string, error: string|null}>
     */
    private function apply(?int $groupId, array $cmids, bool $restrict): array
    {
        $results = [];
        foreach ($cmids as $cmid) {
            if ($groupId === null) {
                $results[] = ['cmid' => $cmid, 'ok' => true, 'restriction_state' => Availability::NO_GROUP_YET, 'error' => null];
                continue;
            }
            try {
                $res = $this->moodle->setGroupRestriction($cmid, $groupId, $restrict);
                $restricted = array_key_exists('restricted', $res)
                    ? (bool) $res['restricted']
                    : Availability::state(isset($res['availability']) && is_string($res['availability']) ? $res['availability'] : null, $groupId, true) === Availability::RESTRICTED;
                $results[] = ['cmid' => $cmid, 'ok' => $restricted === $restrict, 'restriction_state' => $restricted ? Availability::RESTRICTED : Availability::NOT_RESTRICTED,
                    'error' => $restricted === $restrict ? null : 'Moodle saved the activity but the restriction is not in the expected state.'];
            } catch (Throwable $e) {
                $results[] = ['cmid' => $cmid, 'ok' => false, 'restriction_state' => Availability::UNKNOWN, 'error' => self::explain($e->getMessage())];
            }
        }

        return $results;
    }

    private function baseUrl(): ?string
    {
        $base = rtrim((string) config('moodle.base_url'), '/');

        return $base !== '' ? $base : null;
    }

    private static function enableMessage(string $function): string
    {
        return "Enable the web-service function {$function} on the LMS token's external service (Moodle: Site administration → Server → Web services → External services → Functions).";
    }

    /** Names the function to enable when Moodle refused one for access reasons. */
    public static function explain(string $message): string
    {
        if (preg_match('/\[([a-z_]+)\]/', $message, $m) === 1
            && preg_match('/accessexception|access control|not available|external_functions|invalidrecord|webservice_access|HTTP 403/i', $message) === 1) {
            return $message . ' — ' . lcfirst(self::enableMessage($m[1]));
        }

        return $message;
    }
}
