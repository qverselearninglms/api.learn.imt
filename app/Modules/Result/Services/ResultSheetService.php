<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleGradeItemMapping;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustmentBatch;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Modules\Result\Enums\RowFlag;
use Illuminate\Support\Collection;

/** Assembles the C8 ResultSheetSummary / ResultSheet payloads (bulk queries, no per-row N+1). */
class ResultSheetService
{
    public function __construct(private readonly FeeGate $feeGate, private readonly SchemeResolver $schemes, private readonly ResultScope $scope, private readonly WeightResolver $weights)
    {
    }

    /**
     * @param Collection<int, CourseOffering> $offerings
     * @return list<array<string, mixed>>
     */
    public function summaries(Collection $offerings): array
    {
        $offerings = new \Illuminate\Database\Eloquent\Collection($offerings->all());
        $offerings->load(['course.owningDepartment', 'course.programCourses.program', 'semester', 'academicSession', 'lecturers']);
        $ids = $offerings->pluck('id');
        // B20.2 — the offering's real owners are the major program(s) its course's programs
        // belong to, not the session it happens to sit in (see ResultScope::narrow()'s own note).
        $courseMajorProgramIds = $offerings->groupBy('course_id')->map(
            fn ($rows) => $rows->first()->course?->programCourses
                ->pluck('program.major_program_id')->filter()->unique()->values()->all() ?? []
        );
        $sheets = ResultSheet::query()->whereIn('course_offering_id', $ids)->get()->keyBy('course_offering_id');
        $pending = GradeAdjustmentBatch::query()->whereIn('course_offering_id', $ids)->where('status', 'PENDING_APPROVAL')
            ->selectRaw('course_offering_id, count(*) as c')->groupBy('course_offering_id')->pluck('c', 'course_offering_id');

        $submitters = User::query()->whereIn('id', $sheets->pluck('submitted_by')->filter()->unique())->get()->keyBy('id');
        $lecturerIds = $offerings->flatMap(fn ($o) => $o->lecturers->pluck('lecturer_id'))->unique();
        $lecturers = Lecturer::query()->with('user')->whereIn('id', $lecturerIds)->get()->keyBy('id');

        $grades = Grade::query()->whereIn('course_id', $offerings->pluck('course_id'))->whereIn('semester_id', $offerings->pluck('semester_id'))
            ->get(['id', 'course_id', 'semester_id', 'student_id', 'status', 'flags', 'grading_scheme_id'])->groupBy(fn ($g) => $g->course_id.':'.$g->semester_id);

        return $offerings->map(function (CourseOffering $o) use ($sheets, $pending, $lecturers, $grades, $submitters, $courseMajorProgramIds) {
            $sheet = $sheets->get($o->id);
            $rows = $grades->get($o->course_id.':'.$o->semester_id, collect());
            $split = $this->summaryWeights($sheet, $rows, $o);
            $flagged = fn (string $f) => $rows->filter(fn ($g) => in_array($f, $g->flags ?? [], true))->count();

            return [
                // A48 (2026-09-25) — the audit log's own ResultSheet rows are
                // always keyed by the sheet's real id (SheetWorkflowService::
                // transition()), but no response here ever exposed it, so
                // the frontend's audit-trail link had nothing but the
                // offering id to go on. Null until a sheet exists
                // (DRAFT-with-no-row-yet) — same as 'status' falling back
                // to 'DRAFT' just below.
                'sheetId' => $sheet?->id,
                'offeringId' => $o->id, 'courseId' => $o->course_id, 'courseCode' => $o->course?->code, 'courseTitle' => $o->course?->title,
                'creditUnits' => (int) $o->course?->credit_units, 'semesterId' => $o->semester_id, 'semesterName' => $o->semester?->name,
                // B30 item 13 (2026-09-29) — so the sheet UI can disable
                // submit/approve/reject/map actions ahead of time instead of
                // only discovering the 423 SEMESTER_LOCKED on submit.
                'semesterLockedAt' => $o->semester?->locked_at?->toISOString(),
                'academicSession' => $o->academicSession?->name, 'majorProgramId' => $o->academicSession?->major_program_id,
                // B20.2 — the offering's real owner(s), derived from its course's programs; the
                // session-derived 'majorProgramId' above is kept unchanged for backward compat.
                'majorProgramIds' => $courseMajorProgramIds->get($o->course_id, []),
                'departmentName' => $o->course?->owningDepartment?->name, 'status' => $sheet?->status ?? 'DRAFT',
                'studentCount' => $rows->count(),
                'missingCount' => $rows->filter(fn ($g) => in_array(RowFlag::MISSING_CA->value, $g->flags ?? [], true) || in_array(RowFlag::MISSING_EXAM->value, $g->flags ?? [], true))->count(),
                'driftCount' => $flagged(RowFlag::MOODLE_DRIFT->value), 'unmappedItemCount' => (int) ($sheet?->unmapped_item_count ?? 0),
                'pendingAdjustmentBatches' => (int) ($pending[$o->id] ?? 0), 'withheldCount' => $this->withheldCount($o, $rows),
                'lastPulledAt' => $sheet?->last_pulled_at?->toISOString(),
                'lastPullJobId' => $sheet?->last_pull_job_id,
                'submittedBy' => $sheet?->submitted_by !== null ? ['id' => $sheet->submitted_by, 'name' => trim(($submitters[$sheet->submitted_by]->first_name ?? '').' '.($submitters[$sheet->submitted_by]->last_name ?? ''))] : null,
                'submittedAt' => $sheet?->submitted_at?->toISOString(),
                'caWeight' => $split['caWeight'], 'examWeight' => $split['examWeight'], 'weightSource' => $split['weightSource'],
                'lecturers' => $o->lecturers->map(fn ($l) => $lecturers->get($l->lecturer_id))->filter()->map(fn ($l) => ['id' => $l->id, 'name' => trim(($l->user?->first_name ?? '').' '.($l->user?->last_name ?? ''))])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * v1.1 (A46) weight header: Moodle-derived split if present, else the scheme fallback shared by the
     * rows (first row's scheme when they differ), else NONE.
     *
     * @return array{caWeight: float|null, examWeight: float|null, weightSource: 'MOODLE'|'SCHEME'|'NONE'}
     */
    private function summaryWeights(?ResultSheet $sheet, Collection $rows, ?CourseOffering $offering = null): array
    {
        if ($sheet !== null && $sheet->moodle_ca_weight !== null && $sheet->moodle_exam_weight !== null) {
            return ['caWeight' => (float) $sheet->moodle_ca_weight, 'examWeight' => (float) $sheet->moodle_exam_weight, 'weightSource' => 'MOODLE'];
        }

        $schemeId = $rows->pluck('grading_scheme_id')->filter()->first();
        $scheme = $schemeId !== null ? GradingScheme::query()->find($schemeId) : null;

        // Never pulled (no rows yet): show what WOULD apply — the major program's default scheme fallback —
        // instead of a misleading NONE. NONE now only means "neither Moodle nor a scheme supplies weights".
        if ($scheme === null && $rows->isEmpty() && $offering !== null) {
            $defaultId = \App\Models\Result\ResultPolicy::query()->where('major_program_id', $offering->academicSession?->major_program_id)->value('default_grading_scheme_id');
            $scheme = $defaultId !== null ? GradingScheme::query()->find($defaultId) : null;
        }
        $w = $this->weights->resolve($sheet, $scheme);

        return $w === null
            ? ['caWeight' => null, 'examWeight' => null, 'weightSource' => 'NONE']
            : ['caWeight' => $w['ca'], 'examWeight' => $w['exam'], 'weightSource' => $w['source']];
    }

    /** Approved rows that the fee gate WOULD withhold (0 unless the gate is on for the offering's major program). */
    private function withheldCount(CourseOffering $o, Collection $rows): int
    {
        $approved = $rows->where('status', 'APPROVED');
        if ($approved->isEmpty() || ! ResultPolicy::forMajorProgram($o->academicSession?->major_program_id)->fee_gate_enabled) {
            return 0;
        }

        return count($this->feeGate->indebtedStudents($o->academic_session_id, $approved->pluck('student_id')));
    }

    /** @return array{summary: array<string, mixed>, rows: list<array<string, mixed>>} */
    public function sheet(CourseOffering $offering, User $viewer, bool $includeItems): array
    {
        $summary = $this->summaries(collect([$offering]))[0];
        $tutor = $this->scope->isTutorOnly($viewer);

        $grades = Grade::query()->with(['student.user', 'student.program'])->where('course_id', $offering->course_id)->where('semester_id', $offering->semester_id)->orderBy('id')->get();
        $schemes = GradingScheme::query()->whereIn('id', $grades->pluck('grading_scheme_id')->filter()->unique())->get()->keyBy('id');
        $debtors = $this->feeGate->indebtedStudents($offering->academic_session_id, $grades->pluck('student_id'));

        $sheetModel = ResultSheet::query()->where('course_offering_id', $offering->id)->first();
        $sync = $offering->moodleSyncCourse;
        $mappings = $sync !== null ? MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->orderBy('id')->get() : collect();
        $earned = [];
        if ($sync !== null) {
            $userToStudent = \App\Models\User\Student::query()->whereIn('id', $grades->pluck('student_id'))->pluck('id', 'user_id');
            MoodleSyncGrade::query()->with('syncUser')->where('moodle_sync_course_id', $sync->id)->get()->each(function ($g) use (&$earned, $userToStudent) {
                $sid = $userToStudent[$g->syncUser?->user_id] ?? null;
                if ($sid !== null) {
                    $earned[$sid][$g->moodle_grade_item_id] = (float) $g->grade;
                }
            });
        }

        $rows = $grades->map(function (Grade $g) use ($schemes, $debtors, $mappings, $earned, $tutor, $includeItems, $sheetModel) {
            $scheme = $schemes->get($g->grading_scheme_id);
            $weights = $this->weights->resolve($sheetModel, $scheme);
            $scale = $scheme !== null ? $this->schemes->lookup($scheme, $g->total_score !== null ? (float) $g->total_score : null) : null;
            $flags = $g->flags ?? [];

            $missing = [];
            foreach ($mappings->whereIn('component', ['CA', 'EXAM']) as $m) {
                if (! isset($earned[$g->student_id][$m->moodle_grade_item_id]) && $g->source === 'MOODLE') {
                    $missing[] = $m->item_name;
                }
            }

            $row = [
                'gradeId' => $g->id, 'studentId' => $g->student_id, 'matricNumber' => $g->student?->matric_number,
                'studentName' => trim(($g->student?->user?->first_name ?? '').' '.($g->student?->user?->last_name ?? '')),
                'programCode' => $g->student?->program?->code,
                'rawCa' => $g->raw_ca_score !== null ? (float) $g->raw_ca_score : null, 'rawExam' => $g->raw_exam_score !== null ? (float) $g->raw_exam_score : null,
                'ca' => $g->ca_score !== null ? (float) $g->ca_score : null, 'exam' => $g->exam_score !== null ? (float) $g->exam_score : null,
                'total' => $g->total_score !== null ? (float) $g->total_score : null, 'adjustmentTotal' => (float) $g->adjustment_total,
                'caMax' => $weights['ca'] ?? 0, 'examMax' => $weights['exam'] ?? 0,
                'grade' => $scheme?->scheme_type === 'PASS_FAIL' && $g->total_score !== null ? ((float) $g->total_score >= (float) ($scheme->pass_mark ?? 40) ? 'PASS' : 'FAIL') : $scale?->grade,
                'gradePoint' => $g->grade_point !== null ? (float) $g->grade_point : null,
                'gradingSchemeId' => $g->grading_scheme_id, 'status' => $g->status, 'flags' => array_values($flags),
                'missingItems' => $missing, 'hasOutstandingFees' => isset($debtors[$g->student_id]),
            ];

            if ($g->hasFlag(RowFlag::MOODLE_DRIFT->value) && $g->moodle_drift !== null) {
                $row['moodleDrift'] = ['rawCa' => $g->moodle_drift['rawCa'] ?? null, 'rawExam' => $g->moodle_drift['rawExam'] ?? null];
            }

            if ($includeItems) {
                $row['items'] = $mappings->map(fn ($m) => [
                    'moodleGradeItemId' => $m->moodle_grade_item_id, 'name' => $m->item_name, 'component' => $m->component,
                    'earned' => $earned[$g->student_id][$m->moodle_grade_item_id] ?? null, 'max' => (float) $m->grade_max,
                ])->values()->all();
            }

            // C6: a tutor sees raw fields and flags only — never the effective score, grade, or adjustments.
            if ($tutor) {
                foreach (['ca', 'exam', 'total', 'grade', 'gradePoint'] as $k) {
                    $row[$k] = null;
                }
                $row['adjustmentTotal'] = 0.0;
                $row['hasOutstandingFees'] = false;
                $row['flags'] = array_values(array_filter($row['flags'], fn ($f) => $f !== RowFlag::ADJUSTMENT_SUPERSEDED->value));
                unset($row['moodleDrift']);
            }

            return $row;
        })->values()->all();

        return ['summary' => $summary, 'rows' => $rows];
    }

    /** @return list<array<string, mixed>> */
    public function gradeItems(CourseOffering $offering): array
    {
        $sync = $offering->moodleSyncCourse;
        if ($sync === null) {
            return [];
        }
        $names = User::query()->whereIn('id', MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->whereNotNull('mapped_by')->pluck('mapped_by'))->get()->keyBy('id');

        return MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->orderBy('id')->get()->map(fn ($m) => [
            'moodleGradeItemId' => $m->moodle_grade_item_id, 'itemName' => $m->item_name, 'itemIdnumber' => $m->item_idnumber,
            'categoryIdnumber' => $m->category_idnumber, 'gradeMax' => (float) $m->grade_max, 'component' => $m->component, 'source' => $m->source,
            'mappedBy' => $m->mapped_by !== null ? trim(($names[$m->mapped_by]->first_name ?? '').' '.($names[$m->mapped_by]->last_name ?? '')) : null,
        ])->all();
    }
}
