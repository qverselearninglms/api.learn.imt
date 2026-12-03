<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 9 - student_results -> grades (source MANUAL, so a later Moodle
 * grade pull never overwrites history). Course is found by its code first
 * (results carry course_code), then by the old course id.
 */
class ResultsStep extends Step
{
    private array $scales = [];

    public function key(): string
    {
        return 'results';
    }

    public function title(): string
    {
        return 'Results';
    }

    public function description(): string
    {
        return 'Moves every published result into grades (CA, exam, total, grade and grade point), one per student, course and semester. Recompute CGPA afterwards (see the runbook).';
    }

    public function legacyTables(): array
    {
        return ['student_results'];
    }

    public function entities(): array
    {
        return ['grade'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        \App\Modules\LegacyMigration\Support\MoodleCurriculum::forgetLinked();   // a queue worker outlives one run
        $this->eachLegacy($ctx, 'student_results', fn ($r) => $ctx->atomic('grade', 'student_results', $r->id, function () use ($ctx, $lookups, $r) {
            if ($ctx->mapGet('student_results', $r->id, 'grade') !== null) {
                $ctx->skip('grade', 'Already migrated in an earlier run.');

                return;
            }
            [$studentId, $problem] = $lookups->studentOwner($r->user_id);
            if ($studentId === null) {
                $ctx->issue($problem === 'AMBIGUOUS_OWNER' ? 'error' : 'warning', $problem, 'grade', 'student_results', $r->id,
                    $problem === 'AMBIGUOUS_OWNER' ? "Student id {$r->user_id} matches two different migrated students; cannot tell whose result this is." : "Student id {$r->user_id} was not migrated.",
                    ['courseCode' => $r->course_code, 'session' => $r->session]);
                $ctx->count('grade', 'failed');

                return;
            }

            $code = Str::upper(preg_replace('/\s+/', ' ', trim((string) $r->course_code)));
            $courseId = $code !== '' ? DB::table('courses')->where('code', $code)->orWhere('code', str_replace(' ', '', $code))->value('id') : null;
            $courseId = $courseId !== null ? (int) $courseId : ($lookups->courseId($r->course_id) ?? ($code !== '' ? \App\Modules\LegacyMigration\Support\MoodleCurriculum::portalCourseFor($code) : null));
            if ($courseId === null) {
                $inOld = $ctx->legacy->table('courses')->where('id', $r->course_id)->exists();
                $ctx->warning('COURSE_NOT_MIGRATED', 'grade', 'student_results', $r->id, "Course \"{$r->course_code}\" (id {$r->course_id}) was not migrated"
                    . ($inOld ? '. Run the Courses step (live), then Results again.' : ': the old portal no longer has course #' . $r->course_id . ', and no portal or LMS course has this code. Create the course in this app (Courses), then run Results again.'));
                $ctx->count('grade', 'failed');

                return;
            }

            $session = LegacyValues::session($r->session) ?? Lookups::sessionForDate($r->created_at);
            $semesterNo = LegacyValues::semester($r->semester);
            if ($semesterNo === null) {
                $semesterNo = 1;
                $ctx->info('SEMESTER_DEFAULTED', 'grade', 'student_results', $r->id, 'Result has no semester; filed under First Semester.');
            }
            $semesterId = $lookups->semesterId($lookups->sessionId($session), $semesterNo);
            if ($semesterId === null) {
                $ctx->warning('SESSION_NOT_MIGRATED', 'grade', 'student_results', $r->id, "Session \"{$r->session}\" was not migrated.");
                $ctx->count('grade', 'failed');

                return;
            }

            if ($studentId > 0 && DB::table('grades')->where('student_id', $studentId)->where('course_id', $courseId)->where('semester_id', $semesterId)->exists()) {
                $ctx->warning('DUPLICATE_RESULT', 'grade', 'student_results', $r->id, "A grade for {$r->course_code} in this semester already exists for this student; this one was skipped.");
                $ctx->skip('grade', 'The student already has a grade for this course in this semester.');

                return;
            }

            $ca = $this->score($r->in_course) ?? $this->sum($this->score($r->assignment), $this->score($r->quiz));
            $exam = $this->score($r->exam);
            $total = $this->score($r->score);
            [$scaleId, $gradePoint] = $this->scale($r->grade);
            $published = Str::lower((string) $r->status) === 'published';
            $date = LegacyValues::date($r->date_of_result) ?? LegacyValues::date($r->created_at) ?? now();

            $id = $ctx->insert('grades', [
                'student_id' => $studentId,
                'course_id' => $courseId,
                'semester_id' => $semesterId,
                'source' => 'MANUAL',
                'ca_score' => $ca,
                'exam_score' => $exam,
                'total_score' => $total,
                'grade_scale_id' => $scaleId,
                'grade_point' => $gradePoint,
                'status' => $published ? 'PUBLISHED' : 'DRAFT',
                'published_by' => $published ? ($lookups->actorId() ?: null) : null,
                'published_at' => $published ? $date : null,
                'remarks' => LegacyValues::text($r->remarks, 255),
                'flags' => json_encode(['legacyResultId' => $r->id, 'legacyGrade' => $r->grade, 'legacyQualityPoint' => $r->quality_point]),
            ]);
            $ctx->mapPut('student_results', $r->id, 'grade', 'grades', $id);
            // Grade Management lists grades through an offering (2026-11-29).
            if (! $ctx->isDryRun()) {
                \App\Modules\Result\Support\HistoryOfferings::ensure($courseId, (int) $semesterId);
            }
            $ctx->count('grade', 'created');
        }), null, 'Results');
    }

    private function score(mixed $v): ?float
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }
        $f = round((float) $v, 2);

        return ($f >= 0 && $f <= 999.99) ? $f : null;
    }

    private function sum(?float $a, ?float $b): ?float
    {
        return ($a === null && $b === null) ? null : round(($a ?? 0) + ($b ?? 0), 2);
    }

    /** @return array{0:?int,1:?float} grade_scales id and grade point for a letter grade. */
    private function scale(?string $grade): array
    {
        $g = Str::upper(trim((string) $grade));
        if ($g === '') {
            return [null, null];
        }
        if (! array_key_exists($g, $this->scales)) {
            $row = DB::table('grade_scales')->where('grade', $g)->whereNotNull('grade_point')->orderBy('id')->first(['id', 'grade_point']);
            $this->scales[$g] = $row !== null ? [(int) $row->id, (float) $row->grade_point] : [null, null];
        }

        return $this->scales[$g];
    }
}
