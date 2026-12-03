<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleEnrollmentDrift;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * "Only in LMS" enrolments, matched against the portal (2026-11-13: 579
 * students were enrolled in LMS courses with no portal enrolment, and the
 * admin needed each one's LMS category, course and level next to what the
 * portal holds, with every issue and its cause, nothing hidden).
 *
 * report() reads both sides and explains each row; match() applies the safe
 * fixes only:
 *   CLEAR            the student is no longer enrolled (or no longer a
 *                    student) in that LMS course, so the row is stale
 *   LINK_ACCOUNT     the LMS account and the portal account share an email
 *                    but were never linked
 *   LINK_ENROLMENT   the portal already has the enrolment, its LMS record
 *                    just never said SYNCED
 *   MOVE_PROGRAMME   the student sits in a programme the old-portal
 *                    migration created (the "ODL General Studies"
 *                    catch-all for records with no department) that no LMS
 *                    category maps to, and every LMS course they take is in
 *                    one programme: they move to that programme
 *   CREATE_ENROLMENT the portal student has no enrolment in the course's
 *                    offering although the course is in their programme
 * Rows with a blocking issue are listed with the cause and left alone.
 */
final class LmsOnlyEnrollments
{
    /** Issue codes that stop an automatic match. */
    private const BLOCKING = [
        'LMS_USER_DELETED', 'NO_PORTAL_ACCOUNT', 'PORTAL_ACCOUNT_DELETED', 'LMS_ACCOUNT_LINKED_TO_OTHER',
        'PORTAL_ACCOUNT_LINKED_TO_OTHER', 'NOT_A_STUDENT', 'STUDENT_NOT_ACTIVE', 'COURSE_NOT_LINKED',
        'COURSE_NOT_IN_PROGRAMME', 'PORTAL_ENROLMENT_DROPPED',
    ];

    public const CAUSES = [
        'NO_LONGER_IN_LMS' => 'The student is no longer enrolled in this LMS course; the row is out of date.',
        'NO_LONGER_STUDENT_IN_LMS' => 'The user is still in the LMS course but no longer with the student role.',
        'LMS_USER_DELETED' => 'The LMS account has been deleted.',
        'NO_PORTAL_ACCOUNT' => 'No portal account is linked to this LMS account and none has its email.',
        'PORTAL_ACCOUNT_DELETED' => 'The matching portal account has been deleted.',
        'LMS_ACCOUNT_LINKED_TO_OTHER' => 'This LMS account is linked to a different portal account than the one with its email.',
        'PORTAL_ACCOUNT_LINKED_TO_OTHER' => 'The portal account with this email is linked to a different LMS account (duplicate LMS account).',
        'NOT_LINKED' => 'The LMS account and the portal account have the same email but were never linked.',
        'NOT_A_STUDENT' => 'The portal account has no student record (staff, tutor or applicant).',
        'STUDENT_NOT_ACTIVE' => 'The portal student is not ACTIVE.',
        'COURSE_NOT_LINKED' => 'This LMS course is not linked to a portal course offering.',
        'CATEGORY_NOT_MAPPED' => 'The LMS category is not mapped to a portal programme/level, so they cannot be compared.',
        'COURSE_NOT_IN_PROGRAMME' => "The course is not in the student's programme, and the LMS category belongs to another programme.",
        'PROGRAMME_DIFFERS' => "The LMS category's programme differs from the student's programme (the course is still in the student's curriculum).",
        'LEVEL_DIFFERS' => "The LMS category's level differs from the student's current level (carry-over, or the portal level is out of date).",
        'LMS_ENROLMENT_SUSPENDED' => 'The LMS enrolment is suspended or has ended.',
        'PORTAL_ENROLMENT_DROPPED' => 'The portal enrolment exists but is DROPPED or WITHDRAWN; the portal decides, so it is not changed.',
        'PORTAL_ENROLMENT_NOT_SYNCED' => 'The portal has this enrolment but its LMS record is not SYNCED (pending, failed or missing).',
        'NO_PORTAL_ENROLMENT' => 'The portal student has no enrolment in this course offering.',
        'PROGRAMME_FROM_MIGRATION' => "The student's programme was created by the old-portal migration (e.g. \"ODL General Studies\", the catch-all for old records with no department) and no LMS category maps to it.",
        'MOVE_PROGRAMME' => "Every LMS course the student takes is in one programme, so the student can be moved there from the migration's programme.",
        'LMS_PROGRAMMES_CONFLICT' => "The student's LMS courses are in more than one programme, so the right one cannot be chosen automatically.",
        'ALREADY_MATCHED' => 'The portal enrolment exists and is SYNCED to this LMS course; the row is out of date.',
    ];

    public function __construct(
        private readonly MoodleDbReader $moodle,
        private readonly MoodleSyncService $sync,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * @param list<string> $statuses drift statuses to include
     * @return array{generatedAt: string, causes: array<string, string>, summary: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    public function report(array $statuses = ['OPEN', 'DISMISSED'], ?array $driftIds = null): array
    {
        $drifts = MoodleEnrollmentDrift::query()->where('kind', 'ONLY_IN_MOODLE')->whereIn('status', $statuses)
            ->when($driftIds !== null, fn ($q) => $q->whereIn('id', $driftIds))
            ->orderBy('moodle_course_id')->orderBy('id')->get();

        $rows = $this->rows($drifts);

        $byCause = [];
        $byAction = [];
        foreach ($rows as $r) {
            $byCause[$r['cause']] = ($byCause[$r['cause']] ?? 0) + 1;
            $key = $r['match'] === null ? 'NONE' : implode('+', $r['match']['actions']);
            $byAction[$key] = ($byAction[$key] ?? 0) + 1;
        }
        arsort($byCause);

        return [
            'generatedAt' => now()->toISOString(),
            'causes' => self::CAUSES,
            'summary' => [
                'total' => count($rows),
                'open' => count(array_filter($rows, fn ($r) => $r['driftStatus'] === 'OPEN')),
                'dismissed' => count(array_filter($rows, fn ($r) => $r['driftStatus'] === 'DISMISSED')),
                'matchable' => count(array_filter($rows, fn ($r) => $r['match'] !== null)),
                'blocked' => count(array_filter($rows, fn ($r) => $r['match'] === null)),
                'courses' => count(array_unique(array_column($rows, 'moodleCourseId'))),
                'students' => count(array_unique(array_column($rows, 'moodleUserId'))),
                'byCause' => $byCause,
                'byAction' => $byAction,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Applies (or previews) the match for the given rows; null = every
     * matchable OPEN row.
     *
     * @return array{apply: bool, done: int, failed: int, skipped: int, results: list<array<string, mixed>>}
     */
    public function match(?array $driftIds, bool $apply, User $admin): array
    {
        $report = $this->report(['OPEN'], $driftIds);
        $results = [];
        $done = $failed = $skipped = 0;

        foreach ($report['rows'] as $row) {
            if ($row['match'] === null) {
                $skipped++;
                $results[] = ['driftId' => $row['driftId'], 'status' => 'SKIPPED', 'actions' => [], 'message' => $row['causeText']];

                continue;
            }
            if (! $apply) {
                $results[] = ['driftId' => $row['driftId'], 'status' => 'PREVIEW', 'actions' => $row['match']['actions'], 'message' => $row['match']['text']];

                continue;
            }
            try {
                $message = $this->applyRow($row, $admin);
                $done++;
                $results[] = ['driftId' => $row['driftId'], 'status' => 'DONE', 'actions' => $row['match']['actions'], 'message' => $message];
            } catch (Throwable $e) {
                $failed++;
                Log::warning('LMS-only enrolment match failed', ['driftId' => $row['driftId'], 'error' => $e->getMessage()]);
                $results[] = ['driftId' => $row['driftId'], 'status' => 'FAILED', 'actions' => $row['match']['actions'], 'message' => $e->getMessage()];
            }
        }

        if ($apply) {
            $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => 0, 'newValues' => [
                'direction' => 'DRIFT_MATCH_LMS_ONLY', 'done' => $done, 'failed' => $failed, 'skipped' => $skipped,
            ]]);
        }

        return ['apply' => $apply, 'done' => $done, 'failed' => $failed, 'skipped' => $skipped, 'results' => $results];
    }

    /** @param array<string, mixed> $row */
    private function applyRow(array $row, User $admin): string
    {
        $actions = $row['match']['actions'];
        $drift = MoodleEnrollmentDrift::query()->findOrFail($row['driftId']);
        $now = now();

        if ($actions === ['CLEAR']) {
            $drift->update(['status' => 'RESOLVED', 'resolution' => 'AUTO_CLEARED', 'resolution_note' => self::CAUSES[$row['cause']], 'resolved_at' => $now, 'resolved_by' => $admin->id]);

            return 'Cleared: '.self::CAUSES[$row['cause']];
        }

        return DB::transaction(function () use ($row, $actions, $drift, $admin, $now) {
            $notes = [];
            $userId = (int) $row['portal']['userId'];
            if (in_array('LINK_ACCOUNT', $actions, true)) {
                $result = MoodleUserActions::linkIds($userId, (int) $row['moodleUserId'], (string) $row['lms']['username'], 'student');
                if (str_starts_with($result, 'not linked')) {
                    throw new \RuntimeException($result);
                }
                $notes[] = "LMS account #{$row['moodleUserId']} linked to portal account #$userId";
            }
            if (in_array('MOVE_PROGRAMME', $actions, true)) {
                $student = Student::query()->lockForUpdate()->findOrFail($row['portal']['studentId']);
                $to = (int) $row['match']['moveToProgrammeId'];
                if ((int) $student->program_id !== $to) {
                    $from = (int) $student->program_id;
                    $changes = ['program_id' => $to];
                    // A cohort belongs to one programme; one from the old programme no longer fits.
                    if ($student->current_cohort_id !== null && (int) DB::table('cohorts')->where('id', $student->current_cohort_id)->value('program_id') !== $to) {
                        $changes['current_cohort_id'] = null;
                    }
                    $student->update($changes);
                    $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $student->id,
                        'oldValues' => ['program_id' => $from], 'newValues' => $changes + ['source' => 'LMS_ONLY_MATCH']]);
                    $notes[] = "student moved from programme #$from to #$to";
                }
            }
            $syncUser = MoodleSyncUser::query()->where('moodle_user_id', $row['moodleUserId'])->firstOrFail();
            // The newest session's offering of that Moodle course (2026-11-25).
            $syncCourse = MoodleSyncCourse::currentFor((int) $row['moodleCourseId']) ?? throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(MoodleSyncCourse::class);

            if (in_array('CREATE_ENROLMENT', $actions, true)) {
                $offering = $syncCourse->courseOffering()->firstOrFail();
                $enrollment = StudentEnrollment::query()->firstOrCreate(
                    ['student_id' => $row['portal']['studentId'], 'offering_id' => $offering->id],
                    ['semester_id' => $offering->semester_id, 'status' => 'ENROLLED', 'enrolled_at' => now()],
                );
                $this->audit->log(['userId' => $admin->id, 'action' => 'ENROLL', 'entityType' => 'StudentEnrollment', 'entityId' => $enrollment->id, 'newValues' => [
                    'source' => 'LMS_ONLY_MATCH', 'moodleCourseId' => $row['moodleCourseId'], 'moodleUserId' => $row['moodleUserId'],
                ]]);
                $notes[] = "portal enrolment #{$enrollment->id} created";
            } else {
                $enrollment = StudentEnrollment::query()->findOrFail($row['enrolment']['id']);
                $notes[] = "portal enrolment #{$enrollment->id} marked as in the LMS";
            }

            // The LMS enrolment is already there (read from the LMS just now),
            // so the record says SYNCED without another LMS call.
            MoodleSyncEnrollment::query()->updateOrCreate(['enrollment_id' => $enrollment->id], [
                'moodle_sync_user_id' => $syncUser->id,
                'moodle_sync_course_id' => $syncCourse->id,
                'sync_status' => 'SYNCED',
                'sync_direction' => 'PULL',
                'last_sync_at' => $now,
                'sync_error' => null,
            ]);
            $drift->update(['status' => 'RESOLVED', 'resolution' => 'MATCHED_TO_PORTAL', 'resolution_note' => implode('; ', $notes), 'resolved_at' => $now, 'resolved_by' => $admin->id]);

            return ucfirst(implode('; ', $notes)).'.';
        });
    }

    /**
     * @param Collection<int, MoodleEnrollmentDrift> $drifts
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $drifts): array
    {
        if ($drifts->isEmpty()) {
            return [];
        }
        $moodleUserIds = $drifts->pluck('moodle_user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $moodleCourseIds = $drifts->pluck('moodle_course_id')->map(fn ($id) => (int) $id)->unique()->values();
        $studentRoleId = app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class)->student();

        // ---- LMS side ------------------------------------------------------
        $lmsUsers = collect();
        foreach ($moodleUserIds->chunk(500) as $chunk) {
            $lmsUsers = $lmsUsers->merge($this->moodle->table('user')->whereIn('id', $chunk->all())
                ->get(['id', 'username', 'email', 'firstname', 'lastname', 'idnumber', 'suspended', 'deleted']));
        }
        $lmsUsers = $lmsUsers->keyBy(fn ($u) => (int) $u->id);
        $lmsCourses = $this->moodle->table('course')->whereIn('id', $moodleCourseIds->all())
            ->get(['id', 'shortname', 'fullname', 'category', 'visible'])->keyBy(fn ($c) => (int) $c->id);
        $categories = $this->moodle->table('course_categories')->get(['id', 'name', 'parent', 'path', 'idnumber', 'visible'])->keyBy(fn ($c) => (int) $c->id);

        $enrolments = [];   // "userId:courseId" => list of methods
        $roles = [];        // "userId:courseId" => list of role shortnames
        $isStudent = [];    // "userId:courseId" => true
        foreach ($moodleUserIds->chunk(500) as $chunk) {
            $this->moodle->table('user_enrolments as ue')->join('enrol as e', 'e.id', '=', 'ue.enrolid')
                ->whereIn('e.courseid', $moodleCourseIds->all())->whereIn('ue.userid', $chunk->all())
                ->get(['ue.userid', 'e.courseid', 'e.enrol', 'ue.status as ue_status', 'e.status as e_status', 'ue.timestart', 'ue.timeend'])
                ->each(function ($e) use (&$enrolments) {
                    $active = (int) $e->ue_status === 0 && (int) $e->e_status === 0 && ((int) $e->timeend === 0 || (int) $e->timeend > time());
                    $enrolments[(int) $e->userid.':'.(int) $e->courseid][] = [
                        'method' => (string) $e->enrol,
                        'active' => $active,
                        'since' => (int) $e->timestart > 0 ? date('c', (int) $e->timestart) : null,
                        'until' => (int) $e->timeend > 0 ? date('c', (int) $e->timeend) : null,
                    ];
                });
            $this->moodle->table('role_assignments as ra')->join('context as ctx', 'ctx.id', '=', 'ra.contextid')
                ->join('role as r', 'r.id', '=', 'ra.roleid')
                ->where('ctx.contextlevel', 50)->whereIn('ctx.instanceid', $moodleCourseIds->all())->whereIn('ra.userid', $chunk->all())
                ->get(['ra.userid', 'ctx.instanceid as courseid', 'ra.roleid', 'r.shortname'])
                ->each(function ($r) use (&$roles, &$isStudent, $studentRoleId) {
                    $key = (int) $r->userid.':'.(int) $r->courseid;
                    $roles[$key][] = (string) $r->shortname;
                    if ((int) $r->roleid === $studentRoleId) {
                        $isStudent[$key] = true;
                    }
                });
        }

        // ---- Portal side ---------------------------------------------------
        $syncCourses = MoodleSyncCourse::query()->whereIn('moodle_course_id', $moodleCourseIds->all())
            ->with(['courseOffering.course.level', 'courseOffering.academicSession', 'courseOffering.semester'])
            // Several sessions can share a Moodle course (2026-11-25): keyBy keeps the newest session's.
            ->get()->sortBy(fn ($c) => [optional($c->courseOffering?->academicSession?->start_date)->timestamp ?? 0, $c->id])
            ->keyBy(fn ($c) => (int) $c->moodle_course_id);
        $syncUsers = MoodleSyncUser::query()->whereIn('moodle_user_id', $moodleUserIds->all())->get()->keyBy(fn ($u) => (int) $u->moodle_user_id);
        $emails = $lmsUsers->map(fn ($u) => strtolower(trim((string) $u->email)))->filter()->unique()->values();
        $portalByEmail = User::query()->whereIn(DB::raw('LOWER(TRIM(email))'), $emails->all())->get()
            ->groupBy(fn ($u) => strtolower(trim((string) $u->email)));
        $userIds = $syncUsers->pluck('user_id')->merge($portalByEmail->flatten()->pluck('id'))->unique()->values();
        $portalUsers = User::query()->whereIn('id', $userIds->all())->with('roles:id,name')->get()->keyBy('id');
        $linkOfUser = MoodleSyncUser::query()->whereIn('user_id', $userIds->all())->get()->keyBy('user_id');
        $students = Student::query()->whereIn('user_id', $userIds->all())->with(['program', 'currentLevel'])->get()->keyBy('user_id');
        $offeringIds = $syncCourses->pluck('course_offering_id')->filter()->unique()->values();
        $portalEnrolments = StudentEnrollment::query()->whereIn('student_id', $students->pluck('id')->all())->whereIn('offering_id', $offeringIds->all())
            ->with('moodleSyncEnrollment')->get()->keyBy(fn ($e) => $e->student_id.':'.$e->offering_id);
        $courseIds = $syncCourses->map(fn ($c) => $c->courseOffering?->course_id)->filter()->unique()->values();
        $curriculum = ProgramCourse::query()->whereIn('course_id', $courseIds->all())->get(['program_id', 'course_id'])
            ->mapWithKeys(fn ($pc) => [$pc->program_id.':'.$pc->course_id => true]);
        $programs = Program::query()->get(['id', 'name', 'code'])->keyBy('id');
        $levels = Level::query()->get(['id', 'name'])->keyBy('id');

        // Programmes the old-portal migration created that no LMS category
        // maps to, and the programme(s) the LMS puts each student in.
        $migrationPrograms = Schema::hasTable('legacy_run_records')
            ? DB::table('legacy_run_records')->where('new_table', 'programs')->pluck('new_id')->mapWithKeys(fn ($id) => [(int) $id => true])
            : collect();
        $programsInLms = AcademicUnit::query()->whereNotNull('program_id')->whereHas('moodleSyncCategory')->pluck('program_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true]);
        $contexts = [];
        $lmsProgrammesOf = $this->lmsProgrammesOf($moodleUserIds, $studentRoleId, $contexts);

        $rows = [];
        foreach ($drifts as $drift) {
            $muId = (int) $drift->moodle_user_id;
            $mcId = (int) $drift->moodle_course_id;
            $key = "$muId:$mcId";
            $mu = $lmsUsers->get($muId);
            $mc = $lmsCourses->get($mcId);
            $categoryId = $mc !== null ? (int) $mc->category : $syncCourses->get($mcId)?->moodle_category_id;
            $ctx = $contexts[$categoryId ?? 0] ??= $this->sync->resolveCourseCategoryContext($categoryId);
            $syncCourse = $syncCourses->get($mcId);
            $offering = $syncCourse?->courseOffering;
            $issues = [];

            // Portal account: the link first, then the email.
            $link = $syncUsers->get($muId);
            $email = strtolower(trim((string) ($mu->email ?? '')));
            $emailUser = $email !== '' ? ($portalByEmail->get($email)?->sortBy(fn ($u) => $u->deleted_at !== null)->first()) : null;
            $portalUser = $link !== null ? $portalUsers->get($link->user_id) : ($emailUser !== null ? $portalUsers->get($emailUser->id) : null);
            $linkedVia = $link !== null ? 'LINK' : ($portalUser !== null ? 'EMAIL' : null);
            $student = $portalUser !== null ? $students->get($portalUser->id) : null;
            $enrolment = ($student !== null && $offering !== null) ? $portalEnrolments->get($student->id.':'.$offering->id) : null;
            $mapping = $enrolment?->moodleSyncEnrollment;

            // LMS state now.
            $methods = $enrolments[$key] ?? [];
            $inLms = $methods !== [];
            $activeInLms = collect($methods)->contains('active', true);
            $studentInLms = isset($isStudent[$key]);
            if ($mu === null || (int) ($mu->deleted ?? 0) === 1) {
                $issues[] = 'LMS_USER_DELETED';
            }
            if ($inLms && ! $activeInLms) {
                $issues[] = 'LMS_ENROLMENT_SUSPENDED';
            }

            if ($portalUser === null) {
                $issues[] = 'NO_PORTAL_ACCOUNT';
            } else {
                if ($portalUser->deleted_at !== null) {
                    $issues[] = 'PORTAL_ACCOUNT_DELETED';
                }
                if ($link !== null && $emailUser !== null && (int) $emailUser->id !== (int) $link->user_id) {
                    $issues[] = 'LMS_ACCOUNT_LINKED_TO_OTHER';
                }
                if ($link === null) {
                    $other = $linkOfUser->get($portalUser->id);
                    $issues[] = $other !== null ? 'PORTAL_ACCOUNT_LINKED_TO_OTHER' : 'NOT_LINKED';
                }
                if ($student === null) {
                    $issues[] = 'NOT_A_STUDENT';
                } elseif ($student->status !== 'ACTIVE') {
                    $issues[] = 'STUDENT_NOT_ACTIVE';
                }
            }
            if ($offering === null) {
                $issues[] = 'COURSE_NOT_LINKED';
            }
            if ($ctx['programId'] === null && $ctx['levelId'] === null) {
                $issues[] = 'CATEGORY_NOT_MAPPED';
            }
            $inCurriculum = null;
            $moveTo = null;
            $lmsProgs = $lmsProgrammesOf[$muId] ?? [];
            if (count($lmsProgs) > 1) {
                $issues[] = 'LMS_PROGRAMMES_CONFLICT';
            }
            if ($student !== null && isset($migrationPrograms[(int) $student->program_id]) && ! isset($programsInLms[(int) $student->program_id])) {
                $issues[] = 'PROGRAMME_FROM_MIGRATION';
                if (count($lmsProgs) === 1 && $ctx['programId'] !== null && $lmsProgs[0] === (int) $ctx['programId']) {
                    $moveTo = $lmsProgs[0];
                    $issues[] = 'MOVE_PROGRAMME';
                }
            }
            if ($student !== null && $offering !== null) {
                $programmeId = $moveTo ?? (int) $student->program_id;
                $inCurriculum = isset($curriculum[$programmeId.':'.$offering->course_id]);
                $sameProgramme = $ctx['programId'] !== null && (int) $ctx['programId'] === $programmeId;
                if (! $inCurriculum && ! $sameProgramme) {
                    $issues[] = 'COURSE_NOT_IN_PROGRAMME';
                } elseif ($ctx['programId'] !== null && ! $sameProgramme) {
                    $issues[] = 'PROGRAMME_DIFFERS';
                }
                $lmsLevelId = $ctx['levelId'] ?? $offering->course?->level_id;
                if ($lmsLevelId !== null && $student->current_level_id !== null && (int) $lmsLevelId !== (int) $student->current_level_id) {
                    $issues[] = 'LEVEL_DIFFERS';
                }
                if ($enrolment === null) {
                    $issues[] = 'NO_PORTAL_ENROLMENT';
                } elseif ($enrolment->status !== 'ENROLLED') {
                    $issues[] = 'PORTAL_ENROLMENT_DROPPED';
                } elseif ($mapping === null || $mapping->sync_status !== 'SYNCED' || (int) $mapping->moodle_sync_course_id !== (int) $syncCourse->id) {
                    $issues[] = 'PORTAL_ENROLMENT_NOT_SYNCED';
                }
            }

            // The cause shown first, and what a match would do.
            if (! $inLms) {
                $cause = 'NO_LONGER_IN_LMS';
                $match = ['actions' => ['CLEAR'], 'text' => 'Mark the row resolved: the student is no longer in this LMS course.'];
            } elseif (! $studentInLms) {
                $cause = 'NO_LONGER_STUDENT_IN_LMS';
                $match = ['actions' => ['CLEAR'], 'text' => 'Mark the row resolved: the user is in the course with another role ('.implode(', ', array_unique($roles[$key] ?? [])).').'];
            } else {
                $blocking = array_values(array_intersect($issues, self::BLOCKING));
                $cause = $blocking[0] ?? (in_array('PORTAL_ENROLMENT_NOT_SYNCED', $issues, true) ? 'PORTAL_ENROLMENT_NOT_SYNCED'
                    : (in_array('NO_PORTAL_ENROLMENT', $issues, true) ? 'NO_PORTAL_ENROLMENT' : ($issues[0] ?? 'NO_PORTAL_ENROLMENT')));
                $match = null;
                if ($blocking === [] && $student !== null && $offering !== null) {
                    $actions = in_array('NOT_LINKED', $issues, true) ? ['LINK_ACCOUNT'] : [];
                    if ($moveTo !== null) {
                        $actions[] = 'MOVE_PROGRAMME';
                    }
                    if ($enrolment === null) {
                        $actions[] = 'CREATE_ENROLMENT';
                    } elseif (in_array('PORTAL_ENROLMENT_NOT_SYNCED', $issues, true) || $actions !== []) {
                        $actions[] = 'LINK_ENROLMENT';
                    }
                    if ($actions !== []) {
                        $moveText = $moveTo !== null ? 'move the student from '.$this->programmeName($programs, $student->program_id).' to '.$this->programmeName($programs, $moveTo) : null;
                        $match = ['actions' => $actions, 'text' => $this->matchText($actions, $offering, $student, $issues, $moveText), 'moveToProgrammeId' => $moveTo];
                    } else {
                        $cause = 'ALREADY_MATCHED';
                        $match = ['actions' => ['CLEAR'], 'text' => 'Mark the row resolved: the portal already has this enrolment, SYNCED.'];
                    }
                }
            }

            $categoryPath = [];
            $c = $categoryId !== null ? $categories->get($categoryId) : null;
            if ($c !== null) {
                foreach (array_filter(explode('/', (string) $c->path)) as $id) {
                    $categoryPath[] = $categories->get((int) $id)?->name ?? "#$id";
                }
            }

            $rows[] = [
                'driftId' => $drift->id,
                'driftStatus' => $drift->status,
                'detectedAt' => $drift->detected_at?->toISOString(),
                'lastSeenAt' => $drift->last_seen_at?->toISOString(),
                'moodleUserId' => $muId,
                'moodleCourseId' => $mcId,
                'lms' => [
                    'username' => $mu->username ?? null,
                    'email' => $mu->email ?? ($drift->snapshot['email'] ?? null),
                    'name' => $mu !== null ? trim($mu->firstname.' '.$mu->lastname) : ($drift->snapshot['studentName'] ?? null),
                    'idNumber' => ($mu->idnumber ?? '') !== '' ? $mu->idnumber : null,
                    'suspended' => (bool) ($mu->suspended ?? false),
                    'courseShortName' => $mc->shortname ?? $syncCourse?->moodle_short_name,
                    'courseFullName' => $mc->fullname ?? $syncCourse?->moodle_full_name,
                    'courseVisible' => $mc !== null ? (bool) $mc->visible : null,
                    'categoryId' => $categoryId,
                    'categoryName' => $c->name ?? null,
                    'categoryPath' => $categoryPath === [] ? null : implode(' / ', $categoryPath),
                    'enrolled' => $inLms,
                    'enrolmentActive' => $activeInLms,
                    'enrolMethods' => $methods,
                    'roles' => array_values(array_unique($roles[$key] ?? [])),
                    // Every programme the LMS puts this student in (all their student courses).
                    'programmes' => array_values(array_map(fn ($id) => $this->programmeName($programs, $id) ?? "#$id", $lmsProgs)),
                ],
                'category' => [
                    'programmeId' => $ctx['programId'],
                    'programme' => $this->programmeName($programs, $ctx['programId']),
                    'levelId' => $ctx['levelId'],
                    'level' => $ctx['levelId'] !== null ? $levels->get($ctx['levelId'])?->name : null,
                    'termNumber' => $ctx['termNumber'],
                ],
                'portal' => [
                    'userId' => $portalUser?->id,
                    'email' => $portalUser?->email,
                    'name' => $portalUser !== null ? trim($portalUser->first_name.' '.$portalUser->last_name) : null,
                    'linkedVia' => $linkedVia,
                    'linkedToMoodleUserId' => $portalUser !== null ? $linkOfUser->get($portalUser->id)?->moodle_user_id : null,
                    'deleted' => $portalUser?->deleted_at !== null,
                    'roles' => $portalUser?->roles->pluck('name')->values()->all() ?? [],
                    'studentId' => $student?->id,
                    'matricNumber' => $student?->matric_number,
                    'studentStatus' => $student?->status,
                    'programmeId' => $student?->program_id,
                    'programme' => $this->programmeName($programs, $student?->program_id),
                    'levelId' => $student?->current_level_id,
                    'level' => $student?->currentLevel?->name,
                ],
                'offering' => $offering === null ? null : [
                    'id' => $offering->id,
                    'courseId' => $offering->course_id,
                    'courseCode' => $offering->course?->code,
                    'courseTitle' => $offering->course?->title,
                    'courseLevel' => $offering->course?->level?->name,
                    'session' => $offering->academicSession?->name,
                    'semester' => $offering->semester?->name,
                    'status' => $offering->status,
                    'inStudentCurriculum' => $inCurriculum,
                ],
                'enrolment' => $enrolment === null ? null : [
                    'id' => $enrolment->id,
                    'status' => $enrolment->status,
                    'syncStatus' => $mapping?->sync_status,
                    'syncError' => $mapping?->sync_error,
                ],
                'cause' => $cause,
                'causeText' => self::CAUSES[$cause],
                'issues' => array_map(fn ($code) => ['code' => $code, 'text' => self::CAUSES[$code], 'blocking' => in_array($code, self::BLOCKING, true)], array_values(array_unique($issues))),
                'match' => $match,
            ];
        }

        return $rows;
    }

    /**
     * Programme ids the LMS puts each user in: the programme of the category
     * of every course they are a student in.
     *
     * @param array<int, array<string, mixed>> $contexts category context cache
     * @return array<int, list<int>>
     */
    public function lmsProgrammesOf(Collection $moodleUserIds, int $studentRoleId, array &$contexts): array
    {
        $pairs = collect();
        foreach ($moodleUserIds->chunk(500) as $chunk) {
            $pairs = $pairs->merge($this->moodle->table('role_assignments as ra')->join('context as ctx', 'ctx.id', '=', 'ra.contextid')
                ->where('ctx.contextlevel', 50)->where('ra.roleid', $studentRoleId)->whereIn('ra.userid', $chunk->all())
                ->get(['ra.userid', 'ctx.instanceid as courseid']));
        }
        $courseCategory = [];
        foreach ($pairs->pluck('courseid')->map(fn ($id) => (int) $id)->unique()->chunk(500) as $chunk) {
            foreach ($this->moodle->table('course')->whereIn('id', $chunk->all())->get(['id', 'category']) as $c) {
                $courseCategory[(int) $c->id] = (int) $c->category;
            }
        }
        $out = [];
        foreach ($pairs as $p) {
            $category = $courseCategory[(int) $p->courseid] ?? null;
            if ($category === null) {
                continue;
            }
            $programId = ($contexts[$category] ??= $this->sync->resolveCourseCategoryContext($category))['programId'];
            if ($programId !== null) {
                $out[(int) $p->userid][(int) $programId] = true;
            }
        }

        return array_map(fn ($ids) => array_keys($ids), $out);
    }

    private function programmeName(Collection $programs, mixed $id): ?string
    {
        $p = $id !== null ? $programs->get($id) : null;

        return $p === null ? null : trim(($p->code ? $p->code.' - ' : '').$p->name);
    }

    private function matchText(array $actions, $offering, Student $student, array $issues, ?string $moveText = null): string
    {
        $parts = [];
        if ($moveText !== null) {
            $parts[] = $moveText;
        }
        if (in_array('LINK_ACCOUNT', $actions, true)) {
            $parts[] = 'link the LMS account to the portal account with the same email';
        }
        if (in_array('CREATE_ENROLMENT', $actions, true)) {
            $parts[] = "enrol ".($student->matric_number ?: 'the student')." in {$offering->course?->code} on the portal";
        }
        if (in_array('LINK_ENROLMENT', $actions, true)) {
            $parts[] = 'mark the existing portal enrolment as in the LMS';
        }
        $text = ucfirst(implode(', then ', $parts)).'.';
        if (in_array('LEVEL_DIFFERS', $issues, true)) {
            $text .= ' Note: the level differs.';
        }
        if (in_array('PROGRAMME_DIFFERS', $issues, true)) {
            $text .= " Note: the LMS category is another programme's (the course is in the student's curriculum).";
        }

        return $text;
    }
}
