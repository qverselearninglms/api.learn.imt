<?php

namespace App\Modules\ExamClearance\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User\Student;
use App\Modules\ExamClearance\Models\ExamClearanceOverride;
use App\Modules\ExamClearance\Support\ClearanceRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Exam clearance (tuition) — docs/two-phase-progression/README.md "Exam
 * clearance", API_CONTRACTS.md §6. Gathers the inputs for ClearanceRule in a
 * fixed number of queries per call, whether that call is for one student or
 * for every student enrolled in a semester (no N+1): the single-student path
 * is just evaluateMany() with one id.
 */
class ExamClearanceService
{
    /**
     * The three exam settings of a major program's promotion policy, with the
     * contract's defaults when the columns don't exist yet (they're added by
     * the two-phase progression policy migration) or no major program is known.
     *
     * @return array{enabled: bool, min_percent: int, lms_lock: bool}
     */
    public function policyFor(?int $majorProgramId): array
    {
        if ($majorProgramId === null || $majorProgramId <= 0) {
            return ['enabled' => true, 'min_percent' => 50, 'lms_lock' => false];
        }

        // Deliberately not cached on the instance: the controller (and so this
        // service) can outlive one request, and a stale policy would lock or
        // unlock the wrong students. evaluateMany() caches per call instead.
        $policy = PromotionPolicy::forMajorProgram($majorProgramId);

        return [
            'enabled' => (bool) ($policy->exam_clearance_enabled ?? true),
            'min_percent' => (int) ($policy->exam_min_tuition_percent ?? 50),
            'lms_lock' => (bool) ($policy->exam_lms_lock_enabled ?? false),
        ];
    }

    /**
     * The student's own current semester (2026-11-25):
     * ActiveTermResolver::studentTerm(), so a new student is cleared for
     * their admission session's first semester, not the running session's
     * second. For everyone else it is the active semester of their major
     * program's active session, as before.
     */
    public function activeSemesterFor(Student $student): ?Semester
    {
        $student->loadMissing('program');

        return app(\App\Modules\Academic\Services\ActiveTermResolver::class)->studentTerm($student)['semester'];
    }

    public function isLastSemesterOfSession(Semester $semester): bool
    {
        $lastId = Semester::query()
            ->where('academic_session_id', $semester->academic_session_id)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->value('id');

        return (int) $lastId === (int) $semester->id;
    }

    /** @return array<string, mixed> one Clearance object (API_CONTRACTS.md §6) */
    public function forStudent(Student $student, Semester $semester): array
    {
        return $this->evaluateMany($semester, [$student->id])[$student->id];
    }

    /**
     * Clearance for each of the given students in one semester, keyed by student id.
     *
     * @param list<int> $studentIds
     * @return array<int, array<string, mixed>>
     */
    public function evaluateMany(Semester $semester, array $studentIds): array
    {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
        if ($studentIds === []) {
            return [];
        }

        $semester->loadMissing('academicSession');
        /** @var AcademicSession $session */
        $session = $semester->academicSession;
        $isLast = $this->isLastSemesterOfSession($semester);

        $students = Student::query()
            ->with(['user:id,first_name,middle_name,last_name', 'program:id,name,major_program_id', 'currentLevel:id,name', 'admission:id,session_id'])
            ->whereIn('id', $studentIds)
            ->get()
            ->keyBy('id');

        // The level/program the student stands at in this session (phase 1's
        // provisional standing included); OPEN wins over FINALIZED.
        $standings = StudentSessionStanding::query()
            ->with('level:id,name')
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->where('state', '!=', 'VOIDED')
            ->get()
            ->sortBy(fn (StudentSessionStanding $s) => $s->state === 'OPEN' ? 0 : 1)
            ->unique('student_id')
            ->keyBy('student_id');

        $invoicesByUser = $this->tuitionInvoices($students->pluck('user_id')->filter()->all());
        $allInvoices = $invoicesByUser->flatten(1);
        $sessionStarts = AcademicSession::query()
            ->whereIn('id', $allInvoices->pluck('session_id')->merge($allInvoices->pluck('fee_type_session_id'))->filter()->unique()->values()->all())
            ->get(['id', 'name', 'start_date'])
            ->keyBy('id');

        $feeTypes = FeeType::query()
            ->where('category', 'TUITION')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('session_id')->orWhere('session_id', $session->id))
            ->get(['id', 'name', 'amount', 'session_id', 'program_id', 'level_id', 'major_program_id', 'student_type', 'is_mandatory']);

        $overrides = ExamClearanceOverride::query()
            ->with('createdByUser:id,first_name,last_name')
            ->where('semester_id', $semester->id)
            ->whereIn('student_id', $studentIds)
            ->get()
            ->keyBy('student_id');

        $policies = [];
        $out = [];
        foreach ($studentIds as $studentId) {
            /** @var Student|null $student */
            $student = $students->get($studentId);
            if ($student === null) {
                continue;
            }
            $majorProgramId = $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null;
            $standing = $standings->get($studentId);
            $programId = (int) ($standing?->program_id ?? $student->program_id);
            $levelId = $standing?->level_id ?? $student->current_level_id;
            $studentType = $student->admission?->session_id !== null && (int) $student->admission->session_id === (int) $session->id ? 'NEW' : 'RETURNING';

            [$sessionInvoices, $priorInvoices, $sessionFeeTypeIds] = $this->splitInvoices(
                $invoicesByUser->get($student->user_id, collect()), $session, $sessionStarts
            );

            $applicable = $feeTypes->filter(fn (FeeType $ft) => ($ft->major_program_id === null || (int) $ft->major_program_id === $majorProgramId)
                && ($ft->program_id === null || (int) $ft->program_id === $programId)
                && ($ft->level_id === null || ($levelId !== null && (int) $ft->level_id === (int) $levelId))
                && in_array($ft->student_type ?? 'ALL', ['ALL', $studentType], true));

            $missing = $applicable
                ->filter(fn (FeeType $ft) => (bool) ($ft->is_mandatory ?? true) && ! in_array((int) $ft->id, $sessionFeeTypeIds, true))
                ->map(fn (FeeType $ft) => ['id' => (int) $ft->id, 'name' => (string) $ft->name, 'amount' => (string) $ft->amount])
                ->values()
                ->all();

            $policy = $policies[(int) $majorProgramId] ??= $this->policyFor($majorProgramId);
            $override = $overrides->get($studentId);
            $result = ClearanceRule::evaluate($policy, $isLast, $sessionInvoices, $priorInvoices, $missing, $override !== null);

            $out[$studentId] = [
                'student' => [
                    'id' => $student->id,
                    'name' => trim(implode(' ', array_filter([$student->user?->first_name, $student->user?->middle_name, $student->user?->last_name]))),
                    'reg_number' => $student->matric_number,
                    'level' => $standing?->level?->name ?? $student->currentLevel?->name,
                    'program' => $student->program?->name,
                    'major_program_id' => $majorProgramId,
                ],
                'semester' => [
                    'id' => $semester->id,
                    'name' => $semester->name,
                    'session_name' => $session->name,
                    'is_last_in_session' => $isLast,
                ],
                'status' => $result['status'],
                'rule' => $result['rule'],
                'required_percent' => $result['required_percent'],
                'paid_percent' => $result['paid_percent'],
                'session_tuition' => $result['session_tuition'],
                'amount_to_clear' => $result['amount_to_clear'],
                'prior_outstanding' => $result['prior_outstanding'],
                'reasons' => $result['reasons'],
                'override' => $override !== null ? [
                    'id' => $override->id,
                    'reason' => $override->reason,
                    'created_by' => $override->created_by !== null ? ['id' => $override->created_by, 'name' => trim(($override->createdByUser?->first_name ?? '') . ' ' . ($override->createdByUser?->last_name ?? ''))] : null,
                    'created_at' => optional($override->created_at)?->toISOString(),
                ] : null,
                'lms_locked' => $result['lms_locked'],
            ];
        }

        return $out;
    }

    /**
     * Students with at least one ENROLLED enrollment in the semester, narrowed
     * by the list filters (major program ids, offering, name/reg-number search).
     *
     * @param array{major_program_ids?: list<int>|null, course_offering_id?: int|null, search?: string|null} $filters
     * @return list<int>
     */
    public function enrolledStudentIds(Semester $semester, array $filters = []): array
    {
        $query = StudentEnrollment::query()
            ->where('student_enrollments.semester_id', $semester->id)
            ->where('student_enrollments.status', 'ENROLLED')
            ->join('students', 'students.id', '=', 'student_enrollments.student_id');

        if (! empty($filters['course_offering_id'])) {
            $query->where('student_enrollments.offering_id', (int) $filters['course_offering_id']);
        }
        if (array_key_exists('major_program_ids', $filters) && $filters['major_program_ids'] !== null) {
            $query->join('programs', 'programs.id', '=', 'students.program_id')
                ->whereIn('programs.major_program_id', $filters['major_program_ids']);
        }
        if (! empty($filters['search'])) {
            $term = '%' . trim((string) $filters['search']) . '%';
            $query->join('users', 'users.id', '=', 'students.user_id')
                ->where(fn ($q) => $q->where('students.matric_number', 'like', $term)
                    ->orWhere('users.first_name', 'like', $term)
                    ->orWhere('users.last_name', 'like', $term)
                    ->orWhereRaw("CONCAT(COALESCE(users.first_name, ''), ' ', COALESCE(users.last_name, '')) LIKE ?", [$term]));
        }

        return $query->distinct()
            ->orderBy('students.matric_number')
            ->get(['student_enrollments.student_id', 'students.matric_number'])
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * GET /exam-clearance — every matching student evaluated (batched), then
     * filtered by status and paginated in memory; the summary counts the whole
     * filtered population before the status filter.
     *
     * @param array{major_program_ids?: list<int>|null, course_offering_id?: int|null, search?: string|null, status?: string|null} $filters
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, page: int, limit: int, totalPages: int}, summary: array{cleared: int, not_cleared: int, overridden: int, not_applicable: int}}
     */
    public function listForSemester(Semester $semester, array $filters, int $page, int $limit): array
    {
        $all = $this->allForSemester($semester, $filters);

        $summary = ['cleared' => 0, 'not_cleared' => 0, 'overridden' => 0, 'not_applicable' => 0];
        foreach ($all as $row) {
            $summary[strtolower($row['status'])]++;
        }

        if (! empty($filters['status'])) {
            $all = array_values(array_filter($all, fn (array $row) => $row['status'] === $filters['status']));
        }

        $total = count($all);

        return [
            'data' => array_slice($all, ($page - 1) * $limit, $limit),
            'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'totalPages' => (int) max(1, ceil($total / $limit))],
            'summary' => $summary,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function allForSemester(Semester $semester, array $filters): array
    {
        $ids = $this->enrolledStudentIds($semester, $filters);
        $rows = [];
        // Chunked so one huge semester doesn't build a single giant IN () list.
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->evaluateMany($semester, $chunk) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Non-cancelled TUITION invoices of these users, plus the cancelled ones
     * (needed only to tell "never invoiced" from "invoice cancelled on purpose").
     *
     * @param list<int> $userIds
     * @return Collection<int, Collection<int, Invoice>>
     */
    private function tuitionInvoices(array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        return Invoice::query()
            ->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
            ->where('fee_types.category', 'TUITION')
            ->whereIn('invoices.user_id', $userIds)
            ->get([
                'invoices.id', 'invoices.user_id', 'invoices.session_id', 'invoices.invoice_number', 'invoices.fee_type_id',
                'invoices.amount', 'invoices.amount_paid', 'invoices.status', 'invoices.created_at',
                'fee_types.name as fee_type_name', 'fee_types.session_id as fee_type_session_id',
            ])
            ->groupBy('user_id');
    }

    /**
     * Splits one student's tuition invoices into this session's and earlier
     * sessions'. An invoice with no session_id (fee types without a session
     * are invoiced that way by FeeGeneratorService::resolveForUser) takes its
     * fee type's session, else is placed by when it was raised: inside the
     * session's dates → this session, before it → an earlier one.
     *
     * @param Collection<int, Invoice> $invoices
     * @param Collection<int, AcademicSession> $sessions
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<int>}
     */
    private function splitInvoices(Collection $invoices, AcademicSession $session, Collection $sessions): array
    {
        $current = [];
        $prior = [];
        $feeTypeIds = [];
        $start = Carbon::parse($session->start_date);
        $end = $session->end_date !== null ? Carbon::parse($session->end_date) : null;

        foreach ($invoices as $invoice) {
            $sessionId = $invoice->session_id ?? $invoice->fee_type_session_id;
            $sessionName = null;
            if ($sessionId !== null) {
                if ((int) $sessionId === (int) $session->id) {
                    $bucket = 'current';
                } else {
                    $other = $sessions->get((int) $sessionId) ?? AcademicSession::query()->find($sessionId, ['id', 'name', 'start_date']);
                    $bucket = $other !== null && Carbon::parse($other->start_date)->lt($start) ? 'prior' : 'later';
                    $sessionName = $other?->name;
                }
            } else {
                $raised = Carbon::parse($invoice->created_at);
                $bucket = match (true) {
                    $raised->lt($start) => 'prior',
                    $end === null || $raised->lte($end) => 'current',
                    default => 'later',
                };
            }

            if ($bucket === 'current') {
                $feeTypeIds[] = (int) $invoice->fee_type_id;
            }
            if ($invoice->status === 'CANCELLED' || $bucket === 'later') {
                continue;
            }

            $row = [
                'id' => (int) $invoice->id,
                'invoice_number' => (string) $invoice->invoice_number,
                'fee_type' => $invoice->fee_type_name,
                'session_name' => $bucket === 'current' ? $session->name : $sessionName,
                'amount' => (string) $invoice->amount,
                'amount_paid' => (string) ($invoice->amount_paid ?? '0'),
                'status' => (string) $invoice->status,
            ];
            if ($bucket === 'current') {
                $current[] = $row;
            } else {
                $prior[] = $row;
            }
        }

        return [$current, $prior, array_values(array_unique($feeTypeIds))];
    }
}
