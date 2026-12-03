<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\Offerings;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;

/**
 * Step 8 - course registrations (student_course_enrolments) and tutor
 * course assignments. Both attach to a course offering in the right
 * session/semester (created CLOSED for past sessions, OPEN for the current).
 */
class EnrollmentsStep extends Step
{
    public function key(): string
    {
        return 'enrollments';
    }

    public function title(): string
    {
        return 'Course registrations and tutors';
    }

    public function description(): string
    {
        return 'Moves every course registration and every tutor-to-course assignment onto the matching course offering for its session and semester.';
    }

    public function legacyTables(): array
    {
        return ['student_course_enrolments', 'tutor_course_assignment'];
    }

    public function entities(): array
    {
        return ['enrollment', 'tutor_assignment'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $current = $ctx->currentSession();

        $this->eachLegacy($ctx, 'student_course_enrolments', fn ($e) => $ctx->atomic('enrollment', 'student_course_enrolments', $e->id, function () use ($ctx, $lookups, $e, $current) {
            if ($ctx->mapGet('student_course_enrolments', $e->id, 'enrollment') !== null) {
                $ctx->skip('enrollment', 'Already migrated in an earlier run.');

                return;
            }
            [$studentId, $problem] = $lookups->studentOwner($e->user_id);
            $courseId = $lookups->courseId($e->course_id);
            if ($studentId === null || $courseId === null) {
                $this->skip($ctx, 'enrollment', 'student_course_enrolments', $e->id, $problem ?? 'COURSE_NOT_MIGRATED', $e->user_id);

                return;
            }
            $session = Lookups::sessionForDate($e->created_at) ?? $current;
            $sessionId = $lookups->sessionId($session);
            $semesterNo = $courseId > 0 ? (int) (DB::table('courses')->where('id', $courseId)->value('curriculum_semester') ?: 1) : 1;
            $semesterId = $lookups->semesterId($sessionId, $semesterNo);
            if ($semesterId === null) {
                $this->skip($ctx, 'enrollment', 'student_course_enrolments', $e->id, 'SESSION_NOT_MIGRATED', $session);

                return;
            }
            $offeringId = Offerings::ensure($ctx, $courseId, $sessionId, $semesterId, $session === $current ? 'OPEN' : 'CLOSED');
            if ($studentId > 0 && $offeringId > 0 && DB::table('student_enrollments')->where('student_id', $studentId)->where('offering_id', $offeringId)->exists()) {
                $ctx->skip('enrollment', 'The student is already registered for this course offering.');

                return;
            }
            $id = $ctx->insert('student_enrollments', [
                'student_id' => $studentId,
                'offering_id' => $offeringId,
                'semester_id' => $semesterId,
                'status' => 'ENROLLED',
                'enrolled_at' => LegacyValues::date($e->created_at) ?? now(),
            ]);
            $ctx->mapPut('student_course_enrolments', $e->id, 'enrollment', 'student_enrollments', $id);
            $ctx->count('enrollment', 'created');
        }), null, 'Course registrations');

        $this->eachLegacy($ctx, 'tutor_course_assignment', fn ($t) => $ctx->atomic('tutor_assignment', 'tutor_course_assignment', $t->id, function () use ($ctx, $lookups, $t, $current) {
            if ($ctx->mapGet('tutor_course_assignment', $t->id, 'tutor_assignment') !== null) {
                $ctx->skip('tutor_assignment', 'Already migrated in an earlier run.');

                return;
            }
            $lecturerId = $ctx->mapGet('users', $t->tutor_id, 'lecturer');
            $courseId = $lookups->courseId($t->course_id);
            if ($lecturerId === null || $courseId === null) {
                $this->skip($ctx, 'tutor_assignment', 'tutor_course_assignment', $t->id, $lecturerId === null ? 'TUTOR_NOT_MIGRATED' : 'COURSE_NOT_MIGRATED', $t->tutor_id);

                return;
            }
            $session = LegacyValues::session($t->academic_session) ?? Lookups::sessionForDate($t->created_at) ?? $current;
            $sessionId = $lookups->sessionId($session);
            $semesterNo = LegacyValues::semester($t->academic_semester)
                ?? ($courseId > 0 ? (int) (DB::table('courses')->where('id', $courseId)->value('curriculum_semester') ?: 1) : 1);
            $semesterId = $lookups->semesterId($sessionId, $semesterNo);
            if ($semesterId === null) {
                $this->skip($ctx, 'tutor_assignment', 'tutor_course_assignment', $t->id, 'SESSION_NOT_MIGRATED', $session);

                return;
            }
            $offeringId = Offerings::ensure($ctx, $courseId, $sessionId, $semesterId, $session === $current ? 'OPEN' : 'CLOSED');
            if ($offeringId > 0 && $lecturerId > 0 && DB::table('course_offering_lecturers')->where('offering_id', $offeringId)->where('lecturer_id', $lecturerId)->exists()) {
                $ctx->skip('tutor_assignment', 'The tutor is already assigned to this course offering.');

                return;
            }
            $id = $ctx->insert('course_offering_lecturers', ['offering_id' => $offeringId, 'lecturer_id' => $lecturerId, 'role' => 'primary']);
            $ctx->mapPut('tutor_course_assignment', $t->id, 'tutor_assignment', 'course_offering_lecturers', $id);
            $ctx->count('tutor_assignment', 'created');
        }), null, 'Tutor assignments');
    }

    private function skip(RunContext $ctx, string $entity, string $table, int|string $id, string $code, mixed $ref): void
    {
        $messages = [
            'AMBIGUOUS_OWNER' => "Student id $ref matches two different migrated students (one per old table); cannot tell whose record this is.",
            'STUDENT_NOT_MIGRATED' => "Student id $ref was not migrated.",
            'COURSE_NOT_MIGRATED' => 'Its course was not migrated.',
            'TUTOR_NOT_MIGRATED' => "Tutor users #$ref was not migrated as a tutor.",
            'SESSION_NOT_MIGRATED' => "Session \"$ref\" was not migrated.",
        ];
        $severity = $code === 'AMBIGUOUS_OWNER' ? 'error' : 'warning';
        $ctx->issue($severity, $code, $entity, $table, $id, $messages[$code] ?? $code);
        $ctx->count($entity, 'failed');
    }
}
