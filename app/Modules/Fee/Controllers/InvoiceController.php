<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Controllers\Concerns\AuthorizesFee;
use App\Modules\Fee\Requests\ListInvoicesRequest;
use App\Modules\Fee\Requests\WaiveInvoiceRequest;
use App\Modules\Fee\Services\FeeGeneratorService;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    use AuthorizesFee;
    use ScopesByMajorProgram;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly FeeGeneratorService $generator,
    ) {
    }

    public function index(ListInvoicesRequest $request): JsonResponse
    {
        $staff = $this->requireStaffOrPermission($request, 'fee-management.view');
        $payload = $request->validated();

        $query = Invoice::query()->with(['feeType', 'session', 'student.program.department.faculty', 'student.currentLevel', 'student.user']);
        $query = $this->applyMajorProgramScope($query, $staff, 'student.program', $request);

        foreach (['userId' => 'user_id', 'studentId' => 'student_id', 'sessionId' => 'session_id', 'status' => 'status', 'feeTypeId' => 'fee_type_id'] as $input => $column) {
            if (! empty($payload[$input])) {
                $query->where($column, $payload[$input]);
            }
        }

        if (! empty($payload['facultyName'])) {
            $query->whereHas('student.program.department.faculty', fn($q) => $q->where('name', $payload['facultyName']));
        }

        if (! empty($payload['departmentName'])) {
            $query->whereHas('student.program.department', fn($q) => $q->where('name', $payload['departmentName']));
        }

        if (! empty($payload['level'])) {
            $query->whereHas('student.currentLevel', fn($q) => $q->where('numeric_value', $payload['level']));
        }

        $paginator = $query->orderByDesc('id')->paginate($payload['limit'] ?? 15);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Invoice $i) => $this->serialize($i))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $invoices = Invoice::query()->with(['feeType', 'session'])->where('user_id', $user->id)->orderByDesc('id')->get();

        return response()->json(['data' => $invoices->map(fn(Invoice $i) => $this->serialize($i->followCurrentPrice()))->values()->all()]);
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        // Bug fixed 2026-09-16, direct product instruction: this listed a
        // student's invoices by id with no scope check at all — a
        // Foundational-scoped admin could see a Part-Time student's
        // invoices just by knowing their id. Same check show()/index()
        // already apply.
        $student = Student::query()->with('program')->find($studentId);
        $this->assertMajorProgramInScope($admin, $student?->program?->major_program_id);

        $invoices = Invoice::query()->with(['feeType', 'session'])->where('student_id', $studentId)->orderByDesc('id')->get();

        return response()->json(['data' => $invoices->map(fn(Invoice $i) => $this->serialize($i))->values()->all()]);
    }

    public function overdue(Request $request): JsonResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-summary.view');

        $query = Invoice::query()->with(['feeType', 'session', 'student.program'])
            ->where('status', 'OVERDUE')
            ->orderBy('due_date');
        // A33: same scope rule as the invoice list (student's program's major program), ?majorProgramId= narrows.
        $ids = $this->resolveMajorProgramScopeIds($user, $request);
        if ($ids !== null) {
            $query->whereHas('student.program', fn ($p) => $p->whereIn('major_program_id', $ids ?: [0]));
        }
        $invoices = $query->get();

        return response()->json(['data' => $invoices->map(fn(Invoice $i) => $this->serialize($i))->values()->all()]);
    }

    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        $user = $this->requireAdminOrOwner($request, $invoice->user_id);
        $invoice->load(['feeType', 'session', 'payments', 'student.program']);
        if ($user->id !== $invoice->user_id) {
            $this->assertMajorProgramInScope($user, $invoice->student?->program?->major_program_id);
        }

        return response()->json(['data' => $this->serialize($invoice)]);
    }

    /**
     * fee_workflow.md §4 — on-demand resolution / self-healing check.
     */
    public function resolve(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $result = $this->generator->resolveForUser($user);

        return response()->json([
            'created' => $result['created'],
            'invoices' => $result['invoices']->load(['feeType', 'session'])->map(fn(Invoice $i) => $this->serialize($i))->values()->all(),
        ]);
    }

    public function waive(WaiveInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        // Bug fixed 2026-09-16, direct product instruction: show()/index()
        // already enforced major-program scope, but waive()/cancel() —
        // the actual mutating actions — never checked it, letting a
        // scoped admin waive or cancel an out-of-scope invoice directly
        // by id.
        $invoice->loadMissing('student.program');
        $this->assertMajorProgramInScope($admin, $invoice->student?->program?->major_program_id);
        $updated = $this->payments->waiveInvoice($invoice, $request->validated()['reason'], $admin->id);
        // B24.8 — waiveInvoice() returns ->fresh(), which drops every eager-loaded relation, so
        // serialize()'s relationLoaded() checks (feeType, session, student) all failed and every
        // nested field came back null on the waive response specifically (list/show were fine).
        $updated->load(['feeType', 'session', 'student.program', 'student.user']);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function cancel(Request $request, Invoice $invoice): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $invoice->loadMissing('student.program');
        $this->assertMajorProgramInScope($admin, $invoice->student?->program?->major_program_id);
        $updated = $this->payments->cancelInvoice($invoice, $admin->id);
        $updated->load(['feeType', 'session', 'student.program', 'student.user']);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    private function serialize(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'invoiceNumber' => $i->invoice_number,
            'userId' => $i->user_id,
            'studentId' => $i->student_id,
            // A28: student's program's major program, else the fee type's own scope.
            'majorProgramId' => $i->student?->program?->major_program_id ?? $i->feeType?->major_program_id,
            'feeType' => $i->relationLoaded('feeType') && $i->feeType !== null ? [
                'id' => $i->feeType->id,
                'name' => $i->feeType->name,
                'category' => $i->feeType->category,
            ] : ['id' => $i->fee_type_id, 'name' => null, 'category' => null],
            'amount' => number_format((float) $i->amount, 2, '.', ''),
            'amountPaid' => number_format((float) $i->amount_paid, 2, '.', ''),
            'dueDate' => optional($i->due_date)?->toDateString(),
            'status' => $i->status,
            // A47 §11
            'waivedBy' => $i->waived_by !== null ? ['id' => $i->waived_by, 'name' => trim(($i->waivedByUser?->first_name ?? '') . ' ' . ($i->waivedByUser?->last_name ?? ''))] : null,
            'waivedAt' => optional($i->waived_at)?->toISOString(),
            'waiverReason' => $i->waiver_reason,
            'session' => $i->relationLoaded('session') && $i->session !== null
                ? ['id' => $i->session->id, 'name' => $i->session->name]
                : null,
            'student' => $i->relationLoaded('student') && $i->student !== null ? [
                'id' => $i->student->id,
                'matricNumber' => $i->student->matric_number,
                'facultyName' => $i->student->program?->department?->faculty?->name,
                'departmentName' => $i->student->program?->department?->name,
                'programName' => $i->student->program?->name,
                'level' => $i->student->currentLevel?->numeric_value,
                'user' => [
                    'firstName' => $i->student->user?->first_name,
                    'lastName' => $i->student->user?->last_name,
                ],
            ] : null,
            'issuedBy' => $i->issued_by,
            'createdAt' => optional($i->created_at)?->toISOString(),
        ];
    }
}
