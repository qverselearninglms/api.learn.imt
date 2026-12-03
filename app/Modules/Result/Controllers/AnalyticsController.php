<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\GradeScale;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Result\Services\ResultScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only analytics for the Results & Grading dashboard: aggregate counts,
 * grade distribution, program/CGPA trends, and a top-performers leaderboard.
 * result_README.md "Analytics". Every response is computed server-side with
 * GROUP BY / aggregate queries over the full filtered dataset — never a
 * reduction over a single page of `/results/grades`.
 */
class AnalyticsController extends Controller
{
    public function __construct(private readonly ResultScope $scope)
    {
    }

    /** GET /results/dashboard — admin. Optional semesterId/academicSessionId filters. */
    public function dashboard(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->computeOverallStats($request)]);
    }

    private function computeOverallStats(Request $request, array $allow = ['semesterId', 'academicSessionId'], bool $workflow = true): array
    {
        // Columns qualified as grades.* — computeOverallStats() can now be
        // called with the director-grade-summary filter set, whose
        // facultyName/departmentName branches join students/programs
        // (both of which also have their own `status` column), which
        // would otherwise make `status`/`grade_point` ambiguous.
        // Workflow counters (drafts / pending approvals) stay plain status counts;
        // GPA-style figures (pass rate) count PUBLISHED rows only (contract C2.9).
        $counts = $this->filteredGrades($request, $allow, $workflow)
            ->selectRaw(
                "COUNT(*) as total, "
                . "SUM(CASE WHEN grades.status = 'PUBLISHED' THEN 1 ELSE 0 END) as published, "
                . "SUM(CASE WHEN grades.status = 'APPROVED' THEN 1 ELSE 0 END) as approved, "
                . "SUM(CASE WHEN grades.status = 'SUBMITTED' THEN 1 ELSE 0 END) as submitted, "
                . "SUM(CASE WHEN grades.status = 'DRAFT' THEN 1 ELSE 0 END) as draft, "
                . "SUM(CASE WHEN grades.status = 'PUBLISHED' AND grades.grade_point > 0 THEN 1 ELSE 0 END) as passing, "
                . "SUM(CASE WHEN grades.status = 'PUBLISHED' AND grades.grade_point IS NOT NULL THEN 1 ELSE 0 END) as graded"
            )
            ->first();

        // current_cgpa has no semester/session dimension, so this half of the
        // summary is always whole-institution (active students only).
        $cgpaStats = Student::query()->active()->whereNotNull('current_cgpa')
            ->selectRaw('AVG(current_cgpa) as avg_cgpa, MAX(current_cgpa) as max_cgpa')
            ->first();

        $graded = (int) $counts->graded;

        return [
            'totalGrades' => (int) $counts->total,
            'publishedCount' => (int) $counts->published,
            'approvedCount' => (int) $counts->approved,
            'pendingApprovals' => (int) $counts->submitted,
            'draftCount' => (int) $counts->draft,
            'averageCGPA' => $cgpaStats->avg_cgpa !== null ? round((float) $cgpaStats->avg_cgpa, 2) : 0.0,
            'highestCGPA' => $cgpaStats->max_cgpa !== null ? (float) $cgpaStats->max_cgpa : 0.0,
            'passRate' => $graded > 0 ? round(((int) $counts->passing / $graded) * 100, 2) : 0.0,
        ];
    }

    /** GET /results/grades/distribution — admin. Optional semesterId/academicSessionId/programId filters. */
    public function gradeDistribution(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $base = $this->filteredGrades($request, ['semesterId', 'academicSessionId', 'programId'])
            ->whereNotNull('grade_scale_id');

        $total = (clone $base)->count();

        $rows = $base->selectRaw('grade_scale_id, COUNT(*) as count')->groupBy('grade_scale_id')->get();

        $scales = GradeScale::query()->whereIn('id', $rows->pluck('grade_scale_id'))->get()->keyBy('id');

        $data = $rows->map(function ($row) use ($scales, $total) {
            $scale = $scales->get($row->grade_scale_id);

            return [
                'grade' => $scale?->grade,
                'gradePoint' => $scale !== null ? (float) $scale->grade_point : null,
                'count' => (int) $row->count,
                'percentage' => $total > 0 ? round(((int) $row->count / $total) * 100, 2) : 0.0,
            ];
        })->sortByDesc('gradePoint')->values()->all();

        return response()->json(['data' => $data]);
    }

    /** GET /results/programs/performance — admin. Optional semesterId filter. */
    public function programPerformance(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->computeProgramPerformance($request)]);
    }

    private function computeProgramPerformance(Request $request, array $allow = ['semesterId']): array
    {
        $rows = $this->filteredGrades($request, $allow)
            ->join('students', 'students.id', '=', 'grades.student_id')
            ->join('courses', 'courses.id', '=', 'grades.course_id')
            ->selectRaw(
                'students.program_id as program_id, '
                . 'COUNT(DISTINCT grades.student_id) as student_count, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN grades.grade_point * courses.credit_units ELSE 0 END) as weighted_points, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN courses.credit_units ELSE 0 END) as weighted_units, '
                . 'SUM(CASE WHEN grades.grade_point > 0 THEN 1 ELSE 0 END) as passing, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN 1 ELSE 0 END) as graded'
            )
            ->groupBy('students.program_id')
            ->get();

        $programs = Program::query()->whereIn('id', $rows->pluck('program_id'))->get()->keyBy('id');

        return $rows->map(function ($row) use ($programs) {
            $program = $programs->get($row->program_id);
            $units = (float) $row->weighted_units;
            $graded = (int) $row->graded;

            return [
                'programId' => (int) $row->program_id,
                'programName' => $program?->name,
                'programCode' => $program?->code,
                'studentCount' => (int) $row->student_count,
                'avgGPA' => $units > 0 ? round((float) $row->weighted_points / $units, 2) : 0.0,
                'passRate' => $graded > 0 ? round(((int) $row->passing / $graded) * 100, 2) : 0.0,
            ];
        })->values()->all();
    }

    /** The full filter set director-grade-summary accepts, per missing_grade_apis.readme.md §8. */
    private const DIRECTOR_SUMMARY_FILTERS = [
        'facultyName', 'departmentName', 'programName', 'level', 'semesterName',
        'academicYear', 'status', 'search', 'semesterId', 'academicSessionId', 'programId',
        'majorProgramId',
    ];

    /**
     * GET /results/reports/director-grade-summary — admin or
     * grade-reports.view. Backs the Director Grade Reports tab.
     * BACKEND_WORK_STILL_NEEDED (2026-09-14) B7 — rebuilt to the full
     * missing_grade_apis.readme.md §8 contract (filters +
     * gradeDistribution + paginated per-student records), superseding
     * the reduced {overall,byFaculty,byProgram}/semesterId-only version
     * that shipped first. `overall`/`byProgram` are kept alongside the
     * spec's `summary`/`gradeDistribution`/`byFaculty`/`records` — same
     * data, additive, so nothing that already reads the reduced shape
     * breaks.
     */
    public function directorGradeSummary(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'grade-reports.view');

        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        return response()->json(['data' => [
            'summary' => $this->computeOverallStats($request, self::DIRECTOR_SUMMARY_FILTERS, false),
            'overall' => $this->computeOverallStats($request, self::DIRECTOR_SUMMARY_FILTERS, false),
            'gradeDistribution' => $this->computeGradeDistribution($request, self::DIRECTOR_SUMMARY_FILTERS),
            'byFaculty' => $this->computeFacultyPerformance($request, self::DIRECTOR_SUMMARY_FILTERS),
            'byProgram' => $this->computeProgramPerformance($request, self::DIRECTOR_SUMMARY_FILTERS),
            'records' => $this->computeStudentRecords($request, self::DIRECTOR_SUMMARY_FILTERS, $page, $limit),
        ]]);
    }

    /**
     * One row per student (not per Grade — a student with several graded
     * courses in the filtered set collapses to one summary row, since
     * "Grade Reports" is about student-level performance). Paginated —
     * the only director-grade-summary piece that needs to be, since every
     * other section is already a small, bounded aggregate.
     */
    private function computeStudentRecords(Request $request, array $allow, int $page, int $limit): array
    {
        $studentIds = (clone $this->filteredGrades($request, $allow))
            ->select('grades.student_id')
            ->distinct()
            ->pluck('student_id');

        $total = $studentIds->count();
        $pageIds = $studentIds->slice(($page - 1) * $limit, $limit)->values();

        if ($pageIds->isEmpty()) {
            return ['data' => [], 'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit]];
        }

        $perStudent = $this->applyScope(Grade::query(), $request)
            ->whereIn('grades.student_id', $pageIds)
            ->where('grades.status', 'PUBLISHED')
            ->when($request->filled('semesterId'), fn($q) => $q->where('grades.semester_id', $request->integer('semesterId')))
            ->selectRaw(
                'student_id, '
                . 'SUM(CASE WHEN grade_point IS NOT NULL THEN grade_point ELSE 0 END) / NULLIF(SUM(CASE WHEN grade_point IS NOT NULL THEN 1 ELSE 0 END), 0) as avg_grade_point, '
                . 'COUNT(*) as course_count, '
                . 'SUM(CASE WHEN status = \'PUBLISHED\' THEN 1 ELSE 0 END) as published_count'
            )
            ->groupBy('student_id')
            ->get()
            ->keyBy('student_id');

        $students = Student::query()->with(['user', 'program.department.faculty', 'currentLevel'])->whereIn('id', $pageIds)->get()->keyBy('id');

        $rows = $pageIds->map(function ($studentId) use ($perStudent, $students) {
            $student = $students->get($studentId);
            $agg = $perStudent->get($studentId);

            return [
                'studentId' => (int) $studentId,
                'studentName' => $student !== null ? trim(($student->user?->first_name ?? '') . ' ' . ($student->user?->last_name ?? '')) : null,
                'matricNumber' => $student?->matric_number,
                'facultyName' => $student?->program?->department?->faculty?->name,
                'departmentName' => $student?->program?->department?->name,
                'programName' => $student?->program?->name,
                'level' => $student?->currentLevel?->numeric_value,
                'gpa' => $agg !== null && $agg->avg_grade_point !== null ? round((float) $agg->avg_grade_point, 2) : null,
                'courseCount' => (int) ($agg->course_count ?? 0),
                'publishedCount' => (int) ($agg->published_count ?? 0),
                'currentCGPA' => $student?->current_cgpa !== null ? (float) $student->current_cgpa : null,
            ];
        })->values()->all();

        return ['data' => $rows, 'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit]];
    }

    private function computeGradeDistribution(Request $request, array $allow): array
    {
        $base = $this->filteredGrades($request, $allow)->whereNotNull('grade_scale_id');

        $total = (clone $base)->count();

        $rows = $base->selectRaw('grade_scale_id, COUNT(*) as count')->groupBy('grade_scale_id')->get();

        $scales = GradeScale::query()->whereIn('id', $rows->pluck('grade_scale_id'))->get()->keyBy('id');

        return $rows->map(function ($row) use ($scales, $total) {
            $scale = $scales->get($row->grade_scale_id);

            return [
                'grade' => $scale?->grade,
                'gradePoint' => $scale !== null ? (float) $scale->grade_point : null,
                'count' => (int) $row->count,
                'percentage' => $total > 0 ? round(((int) $row->count / $total) * 100, 2) : 0.0,
            ];
        })->sortByDesc('gradePoint')->values()->all();
    }

    private function computeFacultyPerformance(Request $request, array $allow = ['semesterId']): array
    {
        $rows = $this->filteredGrades($request, $allow)
            ->join('students', 'students.id', '=', 'grades.student_id')
            ->join('programs', 'programs.id', '=', 'students.program_id')
            ->join('departments', 'departments.id', '=', 'programs.department_id')
            ->join('faculties', 'faculties.id', '=', 'departments.faculty_id')
            ->selectRaw(
                'faculties.id as faculty_id, faculties.name as faculty_name, '
                . 'COUNT(DISTINCT grades.student_id) as student_count, '
                . 'AVG(grades.grade_point) as avg_gpa, '
                . 'SUM(CASE WHEN grades.grade_point > 0 THEN 1 ELSE 0 END) as passing, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN 1 ELSE 0 END) as graded'
            )
            ->groupBy('faculties.id', 'faculties.name')
            ->get();

        return $rows->map(function ($row) {
            $graded = (int) $row->graded;

            return [
                'facultyId' => (int) $row->faculty_id,
                'facultyName' => $row->faculty_name,
                'studentCount' => (int) $row->student_count,
                'avgGPA' => $row->avg_gpa !== null ? round((float) $row->avg_gpa, 2) : 0.0,
                'passRate' => $graded > 0 ? round(((int) $row->passing / $graded) * 100, 2) : 0.0,
            ];
        })->values()->all();
    }

    /** GET /results/cgpa/trends — admin. Optional programId filter. Whole-institution trend across semesters. */
    public function cgpaTrends(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = CgpaHistory::query()->join('semesters', 'semesters.id', '=', 'cgpa_history.semester_id');

        if ($request->filled('programId')) {
            $studentIds = Student::query()->where('program_id', $request->integer('programId'))->pluck('id');
            $query->whereIn('cgpa_history.student_id', $studentIds);
        }
        $this->limitStudentsToScope($query, $request, 'cgpa_history.student_id');

        $rows = $query
            ->selectRaw(
                'cgpa_history.semester_id as semester_id, '
                . 'AVG(cgpa_history.gpa) as avg_gpa, '
                . 'AVG(cgpa_history.cgpa) as avg_cgpa, '
                . 'MIN(semesters.start_date) as semester_start'
            )
            ->groupBy('cgpa_history.semester_id')
            ->orderBy('semester_start')
            ->get();

        $semesters = Semester::query()->with('academicSession')->whereIn('id', $rows->pluck('semester_id'))->get()->keyBy('id');

        $data = $rows->map(function ($row) use ($semesters) {
            $semester = $semesters->get($row->semester_id);
            $label = $semester !== null ? trim(($semester->academicSession?->name ?? '') . ' ' . $semester->name) : null;

            return [
                'semesterId' => (int) $row->semester_id,
                'semesterLabel' => $label,
                'avgGPA' => round((float) $row->avg_gpa, 2),
                'avgCGPA' => round((float) $row->avg_cgpa, 2),
            ];
        })->values()->all();

        return response()->json(['data' => $data]);
    }

    /** GET /results/students/top-performers — admin. Optional programId filter, limit (default 10, max 100). */
    public function topPerformers(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $limit = min(max((int) $request->integer('limit', 10), 1), 100);

        $query = Student::query()->active()->whereNotNull('current_cgpa')->with(['user', 'program']);

        if ($request->filled('programId')) {
            $query->where('program_id', $request->integer('programId'));
        }

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // "getTopPerformers" — previously send-only). Same style as the
        // majorProgramId filter in filteredGrades() above — a plain
        // display filter, not an enforced caller scope, matching this
        // endpoint's existing programId filter's own lack of enforcement.
        if ($request->filled('majorProgramId')) {
            $query->whereHas('program', fn(Builder $q) => $q->where('major_program_id', $request->integer('majorProgramId')));
        }

        $this->limitStudentsToScope($query, $request, 'students.id');

        $students = $query->orderByDesc('current_cgpa')->limit($limit)->get();

        $data = $students->values()->map(fn(Student $s, int $i) => [
            'rank' => $i + 1,
            'studentId' => $s->id,
            'studentName' => trim(($s->user?->first_name ?? '') . ' ' . ($s->user?->last_name ?? '')),
            'studentMatric' => $s->matric_number,
            'programName' => $s->program?->name,
            'programCode' => $s->program?->code,
            'cgpa' => (float) $s->current_cgpa,
        ])->all();

        return response()->json(['data' => $data]);
    }

    /** GET /results/grades/grouped — admin. Required groupBy: academic_year|semester|program. Same filters as GET /results/grades, plus programId. */
    public function grouped(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $groupBy = $request->query('groupBy');
        abort_unless(
            in_array($groupBy, ['academic_year', 'semester', 'program'], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'groupBy must be one of: academic_year, semester, program.'
        );

        $query = $this->filteredGrades($request, ['semesterId', 'programId', 'status'])
            ->join('students', 'students.id', '=', 'grades.student_id')
            ->join('courses', 'courses.id', '=', 'grades.course_id');

        if ($groupBy === 'academic_year') {
            $query->join('semesters', 'semesters.id', '=', 'grades.semester_id');
        }

        $groupColumn = match ($groupBy) {
            'semester' => 'grades.semester_id',
            'program' => 'students.program_id',
            'academic_year' => 'semesters.academic_session_id',
        };

        $rows = $query
            ->selectRaw(
                "{$groupColumn} as group_key, "
                . 'COUNT(*) as grade_count, '
                . 'COUNT(DISTINCT grades.student_id) as student_count, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN grades.grade_point * courses.credit_units ELSE 0 END) as weighted_points, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN courses.credit_units ELSE 0 END) as weighted_units, '
                . 'SUM(CASE WHEN grades.grade_point > 0 THEN 1 ELSE 0 END) as passing, '
                . 'SUM(CASE WHEN grades.grade_point IS NOT NULL THEN 1 ELSE 0 END) as graded'
            )
            ->groupBy($groupColumn)
            ->get();

        $keys = $rows->pluck('group_key');
        $labels = match ($groupBy) {
            'semester' => Semester::query()->with('academicSession')->whereIn('id', $keys)->get()->keyBy('id')
                ->map(fn(Semester $s) => ['label' => $s->name, 'subLabel' => $s->academicSession?->name]),
            'program' => Program::query()->whereIn('id', $keys)->get()->keyBy('id')
                ->map(fn(Program $p) => ['label' => $p->name, 'subLabel' => $p->code]),
            'academic_year' => AcademicSession::query()->whereIn('id', $keys)->get()->keyBy('id')
                ->map(fn(AcademicSession $s) => ['label' => $s->name, 'subLabel' => null]),
        };

        $data = $rows->map(function ($row) use ($labels) {
            $units = (float) $row->weighted_units;
            $graded = (int) $row->graded;
            $meta = $labels->get($row->group_key);

            return [
                'key' => (string) $row->group_key,
                'label' => $meta['label'] ?? null,
                'subLabel' => $meta['subLabel'] ?? null,
                'gradeCount' => (int) $row->grade_count,
                'studentCount' => (int) $row->student_count,
                'avgGPA' => $units > 0 ? round((float) $row->weighted_points / $units, 2) : 0.0,
                'passRate' => $graded > 0 ? round(((int) $row->passing / $graded) * 100, 2) : 0.0,
            ];
        })->values()->all();

        return response()->json(['data' => $data]);
    }

    /**
     * Base Grade query with the given subset of shared filters applied.
     * $allow limits which query params a given endpoint honors, per its own
     * spec'd filter list.
     */
    /**
     * @param bool $workflow true only for the dashboard's status counters; every other analytic
     *                       is PUBLISHED-only and always scoped to the caller (contract C2.9 / C6).
     */
    private function filteredGrades(Request $request, array $allow, bool $workflow = false): Builder
    {
        $query = $this->applyScope(Grade::query(), $request);
        if (! $workflow) {
            $query->where('grades.status', 'PUBLISHED');
        }

        if (in_array('semesterId', $allow, true) && $request->filled('semesterId')) {
            $query->where('grades.semester_id', $request->integer('semesterId'));
        }

        if (in_array('academicSessionId', $allow, true) && $request->filled('academicSessionId')) {
            $semesterIds = Semester::query()->where('academic_session_id', $request->integer('academicSessionId'))->pluck('id');
            $query->whereIn('grades.semester_id', $semesterIds);
        }

        if (in_array('programId', $allow, true) && $request->filled('programId')) {
            $studentIds = Student::query()->where('program_id', $request->integer('programId'))->pluck('id');
            $query->whereIn('grades.student_id', $studentIds);
        }

        // A15 — every program under this major program, not just one.
        if (in_array('majorProgramId', $allow, true) && $request->filled('majorProgramId')) {
            $studentIds = Student::query()
                ->whereHas('program', fn($q) => $q->where('major_program_id', $request->integer('majorProgramId')))
                ->pluck('id');
            $query->whereIn('grades.student_id', $studentIds);
        }

        if ($workflow && in_array('status', $allow, true) && $request->filled('status')) {
            $query->where('grades.status', $request->query('status'));
        }

        // sandbox/result/missing_grade_apis.readme.md §8 — the fuller
        // director-grade-summary filter set. Each needs a join onto
        // grades.student_id (never applied twice even if more than one of
        // these filters is present — Eloquent's Builder->join() is
        // idempotent per alias here since every branch reuses the same
        // 'students'/'programs'/etc. table names, not a fresh alias).
        if (in_array('facultyName', $allow, true) && $request->filled('facultyName')) {
            $query->join('students as f_students', 'f_students.id', '=', 'grades.student_id')
                ->join('programs as f_programs', 'f_programs.id', '=', 'f_students.program_id')
                ->join('departments as f_departments', 'f_departments.id', '=', 'f_programs.department_id')
                ->join('faculties as f_faculties', 'f_faculties.id', '=', 'f_departments.faculty_id')
                ->where('f_faculties.name', $request->query('facultyName'));
        }

        if (in_array('departmentName', $allow, true) && $request->filled('departmentName')) {
            $query->join('students as d_students', 'd_students.id', '=', 'grades.student_id')
                ->join('programs as d_programs', 'd_programs.id', '=', 'd_students.program_id')
                ->join('departments as d_departments', 'd_departments.id', '=', 'd_programs.department_id')
                ->where('d_departments.name', $request->query('departmentName'));
        }

        if (in_array('programName', $allow, true) && $request->filled('programName')) {
            $programIds = Program::query()->where('name', $request->query('programName'))->pluck('id');
            $studentIds = Student::query()->whereIn('program_id', $programIds)->pluck('id');
            $query->whereIn('grades.student_id', $studentIds);
        }

        if (in_array('level', $allow, true) && $request->filled('level')) {
            $studentIds = Student::query()->whereHas('currentLevel', fn($q) => $q->where('numeric_value', $request->integer('level')))->pluck('id');
            $query->whereIn('grades.student_id', $studentIds);
        }

        if (in_array('semesterName', $allow, true) && $request->filled('semesterName')) {
            $semesterIds = Semester::query()->where('name', $request->query('semesterName'))->pluck('id');
            $query->whereIn('grades.semester_id', $semesterIds);
        }

        if (in_array('academicYear', $allow, true) && $request->filled('academicYear')) {
            $semesterIds = Semester::query()
                ->whereHas('academicSession', fn($q) => $q->where('name', $request->query('academicYear')))
                ->pluck('id');
            $query->whereIn('grades.semester_id', $semesterIds);
        }

        if (in_array('search', $allow, true) && $request->filled('search')) {
            $term = $request->query('search');
            $studentIds = Student::query()
                ->where('matric_number', 'like', "%{$term}%")
                ->orWhereHas('user', fn($q) => $q->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%"))
                ->pluck('id');
            $query->whereIn('grades.student_id', $studentIds);
        }

        return $query;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Contract C6: results.analytics.view (SUPER_ADMIN, ADMIN, DEAN, HOD, DIRECTOR), data limited to the caller's scope. */
    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->hasAnyPermission(['results.analytics.view', 'grades-summary.view']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Restricts a Grade query to grades whose offering is in the caller's C6 scope (no-op for unrestricted callers). */
    private function applyScope(Builder $query, Request $request): Builder
    {
        $user = $request->user();
        if (! $user instanceof User || $this->scope->isUnrestricted($user)) {
            return $query;
        }

        $offeringIds = $this->scope->offerings($user)->select('course_offerings.id');

        return $query->whereExists(fn ($s) => $s->select(DB::raw(1))->from('course_offerings as co')
            ->whereColumn('co.course_id', 'grades.course_id')->whereColumn('co.semester_id', 'grades.semester_id')->whereIn('co.id', $offeringIds));
    }

    /** Students-keyed queries (CGPA history, leaderboard): only students who have a grade in scope. */
    private function limitStudentsToScope($query, Request $request, string $studentColumn): void
    {
        $user = $request->user();
        if (! $user instanceof User || $this->scope->isUnrestricted($user)) {
            return;
        }
        $query->whereIn($studentColumn, $this->applyScope(Grade::query(), $request)->select('grades.student_id'));
    }

    /**
     * Same as requireAdmin(), but also lets through anyone holding the given
     * permission — e.g. DIRECTOR on /results/reports/director-grade-summary,
     * whose own Permission catalog entry already claims grade-reports.view
     * gates it, but which requireAdmin()'s plain role check never actually
     * consulted (see the BURSARY/DIRECTOR 403 bug report, 2026-09-12).
     */
    private function requireAdminOrPermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless(
            $user->hasAnyPermission(['results.analytics.view', 'grades-summary.view']) || $user->hasPermission($permission),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }
}
