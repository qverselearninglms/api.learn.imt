<?php

namespace App\Modules\ExamClearance\Services;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Modules\ExamClearance\Models\ExamClearanceLmsGroup;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moodle exam lock (docs/two-phase-progression/README.md "Moodle exam lock"):
 * every Moodle course mapped to an offering of the semester keeps a group
 * named "Exam cleared" holding the enrolled students who may sit the exam;
 * quizzes are restricted to that group on the Moodle side (manual setup).
 *
 * Only the four core_group_* functions the README lists are used — there is
 * no "list members" call, so a sync adds every allowed student and removes
 * every locked one among the offering's enrolled students (both idempotent
 * in Moodle). Students dropped from the offering are unenrolled from the
 * Moodle course, which removes their group membership on Moodle's side.
 *
 * Never throws: a Moodle failure is recorded on the offering's
 * exam_clearance_lms_groups row (status FAILED + error) and logged.
 */
class ExamClearanceLmsSyncService
{
    /** Batch size for add/delete member calls — keeps the form-encoded POST small. */
    private const MEMBER_BATCH = 200;

    public function __construct(
        private readonly MoodleApiClient $moodle,
        private readonly ExamClearanceService $clearance,
    ) {
    }

    /**
     * Offerings of the semester; with a major program, only those that have
     * an enrolled student of it (an institution-wide session's offerings can
     * be shared between major programs).
     *
     * @return Collection<int, CourseOffering>
     */
    public function offeringsInScope(Semester $semester, ?int $majorProgramId): Collection
    {
        $query = CourseOffering::query()->with('course:id,code,title')->where('semester_id', $semester->id)->where('status', '!=', 'CANCELLED');
        if ($majorProgramId !== null) {
            $query->whereHas('enrollments', fn ($q) => $q->where('status', 'ENROLLED')
                ->whereHas('student.program', fn ($p) => $p->where('major_program_id', $majorProgramId)));
        }

        return $query->orderBy('id')->get();
    }

    /** @return array{offerings: int, synced: int, failed: int} */
    public function syncSemester(int $semesterId, ?int $majorProgramId): array
    {
        $semester = Semester::query()->find($semesterId);
        if ($semester === null) {
            Log::warning('Exam clearance LMS sync: semester not found', ['semesterId' => $semesterId]);

            return ['offerings' => 0, 'synced' => 0, 'failed' => 0];
        }

        $offerings = $this->offeringsInScope($semester, $majorProgramId);

        // One batched clearance evaluation for every enrolled student of the
        // semester, shared by all offerings.
        $clearances = $this->clearance->evaluateMany($semester, $this->clearance->enrolledStudentIds($semester));

        $synced = 0;
        $failed = 0;
        foreach ($offerings as $offering) {
            $row = $this->syncOffering($offering, $clearances);
            $row->status === 'SYNCED' ? $synced++ : $failed++;
        }

        Log::info('Exam clearance LMS sync finished', ['semesterId' => $semesterId, 'majorProgramId' => $majorProgramId, 'offerings' => $offerings->count(), 'synced' => $synced, 'failed' => $failed]);

        return ['offerings' => $offerings->count(), 'synced' => $synced, 'failed' => $failed];
    }

    /**
     * Brings one offering's "Exam cleared" group in line with its enrolled
     * students' clearance.
     *
     * @param array<int, array<string, mixed>>|null $clearances precomputed, keyed by student id
     */
    public function syncOffering(CourseOffering $offering, ?array $clearances = null): ExamClearanceLmsGroup
    {
        $row = ExamClearanceLmsGroup::query()->firstOrNew(['course_offering_id' => $offering->id]);

        $mapping = MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->first();
        if ($mapping === null) {
            return $this->fail($row, null, 'This offering has no Moodle course yet — push it from Moodle Sync first.');
        }
        $row->moodle_course_id = (int) $mapping->moodle_course_id;

        try {
            $groupId = $this->ensureGroup($row, (int) $mapping->moodle_course_id);

            $enrollments = StudentEnrollment::query()
                ->with(['student:id,user_id', 'moodleSyncEnrollment:id,enrollment_id,sync_status'])
                ->where('offering_id', $offering->id)
                ->where('status', 'ENROLLED')
                ->get();

            if ($clearances === null || array_diff($enrollments->pluck('student_id')->all(), array_keys($clearances)) !== []) {
                $semester = Semester::query()->findOrFail($offering->semester_id);
                $clearances = ($clearances ?? []) + $this->clearance->evaluateMany($semester, $enrollments->pluck('student_id')->all());
            }

            $moodleUsers = MoodleSyncUser::query()->whereIn('user_id', $enrollments->pluck('student.user_id')->filter()->all())->pluck('moodle_user_id', 'user_id');

            $add = [];
            $remove = [];
            foreach ($enrollments as $enrollment) {
                $moodleUserId = $moodleUsers->get($enrollment->student?->user_id);
                // Not on Moodle / not enrolled there yet: Moodle refuses group
                // membership for a user who isn't enrolled in the course.
                if ($moodleUserId === null || $enrollment->moodleSyncEnrollment?->sync_status !== 'SYNCED') {
                    continue;
                }
                $member = ['groupid' => $groupId, 'userid' => (int) $moodleUserId];
                $locked = (bool) ($clearances[$enrollment->student_id]['lms_locked'] ?? false);
                if ($locked) {
                    $remove[] = $member;
                } else {
                    $add[] = $member;
                }
            }

            foreach (array_chunk($add, self::MEMBER_BATCH) as $batch) {
                $this->moodle->addGroupMembers($batch);
            }
            foreach (array_chunk($remove, self::MEMBER_BATCH) as $batch) {
                $this->moodle->deleteGroupMembers($batch);
            }

            $row->fill(['status' => 'SYNCED', 'member_count' => count($add), 'error' => null, 'last_synced_at' => now()])->save();

            return $row;
        } catch (Throwable $e) {
            return $this->fail($row, $e, $e->getMessage());
        }
    }

    /**
     * One student's membership in the groups of their enrolled offerings —
     * after a payment, an override change or a new enrollment. Without a
     * semester or offering, every not-yet-locked semester they're enrolled in.
     */
    public function syncStudent(int $studentId, ?int $semesterId = null, ?int $offeringId = null): void
    {
        $query = StudentEnrollment::query()
            ->with(['student:id,user_id', 'moodleSyncEnrollment:id,enrollment_id,sync_status', 'offering'])
            ->where('student_id', $studentId)
            ->where('status', 'ENROLLED');
        if ($offeringId !== null) {
            $query->where('offering_id', $offeringId);
        } elseif ($semesterId !== null) {
            $query->where('semester_id', $semesterId);
        } else {
            $query->whereIn('semester_id', Semester::query()->whereNull('locked_at')->select('id'));
        }
        $enrollments = $query->get();
        if ($enrollments->isEmpty()) {
            return;
        }

        $moodleUserId = MoodleSyncUser::query()->where('user_id', $enrollments->first()->student?->user_id)->value('moodle_user_id');
        if ($moodleUserId === null) {
            Log::info('Exam clearance LMS sync: student has no Moodle account yet; nothing to sync', ['studentId' => $studentId]);

            return;
        }

        foreach ($enrollments->groupBy('semester_id') as $semId => $semesterEnrollments) {
            $semester = Semester::query()->find($semId);
            if ($semester === null) {
                continue;
            }
            $clearance = $this->clearance->evaluateMany($semester, [$studentId])[$studentId] ?? null;
            if ($clearance === null) {
                continue;
            }

            foreach ($semesterEnrollments as $enrollment) {
                if ($enrollment->moodleSyncEnrollment?->sync_status !== 'SYNCED') {
                    continue;
                }
                $row = ExamClearanceLmsGroup::query()->firstOrNew(['course_offering_id' => $enrollment->offering_id]);
                $mapping = MoodleSyncCourse::query()->where('course_offering_id', $enrollment->offering_id)->first();
                if ($mapping === null) {
                    $this->fail($row, null, 'This offering has no Moodle course yet — push it from Moodle Sync first.');
                    continue;
                }
                $row->moodle_course_id = (int) $mapping->moodle_course_id;

                try {
                    $groupId = $this->ensureGroup($row, (int) $mapping->moodle_course_id);
                    $member = [['groupid' => $groupId, 'userid' => (int) $moodleUserId]];
                    if ($clearance['lms_locked']) {
                        $this->moodle->deleteGroupMembers($member);
                    } else {
                        $this->moodle->addGroupMembers($member);
                    }
                    // member_count is only recounted by a full offering sync.
                    $row->fill(['status' => 'SYNCED', 'error' => null, 'last_synced_at' => now()])->save();
                } catch (Throwable $e) {
                    $this->fail($row, $e, $e->getMessage());
                }
            }
        }
    }

    /** The course's "Exam cleared" group id, created when missing (or deleted on the Moodle side). */
    private function ensureGroup(ExamClearanceLmsGroup $row, int $moodleCourseId): int
    {
        $groups = $this->moodle->getCourseGroups($moodleCourseId);
        foreach ($groups as $group) {
            $id = (int) ($group['id'] ?? 0);
            if ($id > 0 && (($row->moodle_group_id !== null && $id === (int) $row->moodle_group_id) || ($group['name'] ?? null) === ExamClearanceLmsGroup::GROUP_NAME)) {
                $row->moodle_group_id = $id;

                return $id;
            }
        }

        $created = $this->moodle->createGroups([[
            'courseid' => $moodleCourseId,
            'name' => ExamClearanceLmsGroup::GROUP_NAME,
            'description' => 'Managed by the student portal: students cleared to sit this course\'s exams (tuition). Do not edit by hand — changes are overwritten on the next sync.',
        ]]);
        $id = (int) ($created[0]['id'] ?? 0);
        if ($id <= 0) {
            throw new \RuntimeException('Moodle API call [core_group_create_groups] returned no group id.');
        }
        $row->moodle_group_id = $id;

        return $id;
    }

    private function fail(ExamClearanceLmsGroup $row, ?Throwable $e, string $message): ExamClearanceLmsGroup
    {
        $error = self::explain($message);
        Log::warning('Exam clearance LMS sync failed for an offering', ['offeringId' => $row->course_offering_id, 'error' => $error, 'exception' => $e !== null ? $e::class : null]);

        try {
            $row->fill(['status' => 'FAILED', 'error' => $error, 'last_synced_at' => now()])->save();
        } catch (Throwable $saveError) {
            Log::warning('Could not record an exam clearance LMS sync failure', ['offeringId' => $row->course_offering_id, 'error' => $saveError->getMessage()]);
        }

        return $row;
    }

    /**
     * Adds the fix to a Moodle error when the cause is a web-service function
     * missing from the token's external service (the usual first-run failure).
     */
    public static function explain(string $message): string
    {
        if (preg_match('/\[(core_group_[a-z_]+)\]/', $message, $m) === 1
            && preg_match('/accessexception|access control|not available|external_functions|invalidrecord|webservice_access|HTTP 403/i', $message) === 1) {
            return $message . " — enable the web-service function {$m[1]} on the LMS token's external service (Moodle: Site administration → Server → Web services → External services → Functions).";
        }

        return $message;
    }
}
