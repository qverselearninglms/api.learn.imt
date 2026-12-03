<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Modules\Fee\Controllers\Concerns\AuthorizesFee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    use AuthorizesFee;
    use ScopesByMajorProgram;

    public function summary(Request $request): JsonResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-summary.view');

        $query = Invoice::query();
        $this->applyFilters($query, $request);
        $this->scopeInvoices($query, $user, $request);

        $totals = $query->selectRaw('COUNT(*) as invoice_count, SUM(amount) as total_invoiced, SUM(amount_paid) as total_collected')->first();

        return response()->json(['data' => [
            'invoiceCount' => (int) $totals->invoice_count,
            'totalInvoiced' => number_format((float) $totals->total_invoiced, 2, '.', ''),
            'totalCollected' => number_format((float) $totals->total_collected, 2, '.', ''),
        ]]);
    }

    public function outstanding(Request $request): JsonResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-summary.view');

        $query = Invoice::query()->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE']);
        $this->applyFilters($query, $request);
        $this->scopeInvoices($query, $user, $request);

        $rows = $query->selectRaw('fee_type_id, SUM(amount) as total_invoiced, SUM(amount_paid) as total_paid, COUNT(DISTINCT user_id) as student_count')
            ->groupBy('fee_type_id')
            ->get();

        $feeTypes = FeeType::query()->whereIn('id', $rows->pluck('fee_type_id'))->get()->keyBy('id');

        return response()->json(['data' => $rows->map(function ($row) use ($feeTypes) {
            $totalInvoiced = (float) $row->total_invoiced;
            $totalPaid = (float) $row->total_paid;

            return [
                'feeTypeId' => (int) $row->fee_type_id,
                'feeTypeName' => $feeTypes->get($row->fee_type_id)?->name,
                'totalInvoiced' => number_format($totalInvoiced, 2, '.', ''),
                'totalPaid' => number_format($totalPaid, 2, '.', ''),
                'totalOutstanding' => number_format($totalInvoiced - $totalPaid, 2, '.', ''),
                'studentCount' => (int) $row->student_count,
            ];
        })->values()->all()]);
    }

    /**
     * GET /fees/reports/collections-trend?months= — monthly collected
     * (actual COMPLETED payments, bucketed by paid_at) vs expected (total
     * invoiced, bucketed by due_date). Backs the Director Financial tab's
     * monthly revenue chart. Same zero-fill-loop pattern as
     * EnrollmentController::trend()/AuditLogController::stats().
     */
    public function collectionsTrend(Request $request): JsonResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-summary.view');
        $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);   // A33

        $months = min(max((int) $request->integer('months', 6), 1), 24);
        $windowStart = now()->subMonths($months - 1)->startOfMonth();

        $collectedRows = Payment::query()
            ->selectRaw("DATE_FORMAT(paid_at, '%Y-%m') as month")
            ->selectRaw('SUM(amount) as collected')
            ->where('status', 'COMPLETED')
            ->where('paid_at', '>=', $windowStart)
            ->when($scopeIds !== null, fn ($q) => $q->whereHas('invoice', $this->invoiceScope($scopeIds)))
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $expectedRows = Invoice::query()
            ->selectRaw("DATE_FORMAT(due_date, '%Y-%m') as month")
            ->selectRaw('SUM(amount) as expected')
            ->where('due_date', '>=', $windowStart)
            // B30.7a (2026-09-29 bruno re-audit) — a real live 500 for
            // DIRECTOR/any unrestricted (scope 'ALL') caller: this used to
            // pass $this->invoiceScope($scopeIds) directly as when()'s
            // callback, which PHP evaluates eagerly as an argument
            // expression regardless of the boolean condition — so
            // invoiceScope(array $ids) got called with $scopeIds === null
            // even when the condition was false, throwing a TypeError
            // against its strict `array` type hint. Deferred into a real
            // closure, same as the $collectedRows query just above it.
            ->when($scopeIds !== null, fn ($q) => $q->where($this->invoiceScope($scopeIds)))
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $trend = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $month = now()->subMonths($i)->format('Y-m');

            $trend[] = [
                'month' => $month,
                'collected' => number_format((float) ($collectedRows->get($month)->collected ?? 0), 2, '.', ''),
                'expected' => number_format((float) ($expectedRows->get($month)->expected ?? 0), 2, '.', ''),
            ];
        }

        return response()->json(['data' => $trend]);
    }

    /**
     * GET /fees/reports/payments-by-category (2026-11-25): payments grouped by
     * fee category and fee type, and the payments themselves (our reference,
     * the gateway's reference, the Service ID sent), so they can be matched
     * to the gateway's dashboard. ?format=csv downloads every row.
     * Filters: from, to (paid date), gateway, sessionId, feeTypeId,
     * category, status (default COMPLETED), page, limit.
     */
    public function paymentsByCategory(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-summary.view');
        $f = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'gateway' => ['nullable', 'string', 'max:40'], 'sessionId' => ['nullable', 'integer'],
            'feeTypeId' => ['nullable', 'integer'], 'category' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'in:COMPLETED,PENDING,FAILED,REVIEW,ALL'],
            'page' => ['nullable', 'integer', 'min:1'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'format' => ['nullable', 'in:json,csv'],
        ]);

        $ids = $this->resolveMajorProgramScopeIds($user, $request);
        $status = $f['status'] ?? 'COMPLETED';
        $query = Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->leftJoin('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
            // The payment's own session (2026-11-25), else the invoice's.
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', \Illuminate\Support\Facades\DB::raw('COALESCE(payments.session_id, invoices.session_id)'))
            ->leftJoin('users', 'users.id', '=', 'invoices.user_id')
            ->leftJoin('students', 'students.user_id', '=', 'invoices.user_id')
            ->when($status !== 'ALL', fn ($q) => $q->where('payments.status', $status))
            ->where('payments.is_test_mode', false)
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('payments.paid_at', '>=', \Illuminate\Support\Carbon::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('payments.paid_at', '<=', \Illuminate\Support\Carbon::parse($d)->endOfDay()))
            ->when($f['gateway'] ?? null, fn ($q, $g) => $q->where('payments.gateway', $g))
            ->when($f['sessionId'] ?? null, fn ($q, $id) => $q->where(\Illuminate\Support\Facades\DB::raw('COALESCE(payments.session_id, invoices.session_id)'), $id))
            ->when($f['feeTypeId'] ?? null, fn ($q, $id) => $q->where('invoices.fee_type_id', $id))
            ->when($f['category'] ?? null, fn ($q, $c) => $q->where('fee_types.category', $c))
            ->when($ids !== null, fn ($q) => $q->whereIn('payments.invoice_id', Invoice::query()->where($this->invoiceScope($ids))->select('id')));

        $columns = [
            'payments.id', 'payments.reference_number', 'payments.gateway_transaction_id', 'payments.gateway', 'payments.method', 'payments.amount',
            'payments.status', 'payments.paid_at', 'payments.gateway_service_code',
            'invoices.invoice_number', 'fee_types.name as fee_name', 'fee_types.category as fee_category',
            'academic_sessions.name as session_name', 'users.first_name', 'users.last_name', 'users.email', 'students.matric_number',
        ];
        $row = fn ($p) => [
            'paymentId' => (int) $p->id,
            'reference' => $p->reference_number,
            'gatewayReference' => $p->gateway_transaction_id,
            'gateway' => $p->gateway,
            'method' => $p->method,
            'serviceCode' => $p->gateway_service_code,
            'amount' => number_format((float) $p->amount, 2, '.', ''),
            'status' => $p->status,
            'paidAt' => $p->paid_at ? \Illuminate\Support\Carbon::parse($p->paid_at)->toIso8601String() : null,
            'category' => $p->fee_category ?? 'UNCATEGORISED',
            'feeType' => $p->fee_name,
            'session' => $p->session_name,
            'invoiceNumber' => $p->invoice_number,
            'payer' => trim(($p->first_name ?? '').' '.($p->last_name ?? '')),
            'email' => $p->email,
            'matricNumber' => $p->matric_number,
        ];

        if (($f['format'] ?? 'json') === 'csv') {
            $file = 'payments-by-category-'.now()->format('Y-m-d').'.csv';

            return response()->streamDownload(function () use ($query, $columns, $row) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Paid at', 'Our reference', 'Gateway reference', 'Gateway', 'Service ID', 'Category', 'Fee', 'Session', 'Invoice', 'Payer', 'Email', 'Matric number', 'Amount', 'Status']);
                (clone $query)->select($columns)->orderBy('payments.id')->chunk(500, function ($chunk) use ($out, $row) {
                    foreach ($chunk as $p) {
                        $r = $row($p);
                        fputcsv($out, [$r['paidAt'], $r['reference'], $r['gatewayReference'], $r['gateway'], $r['serviceCode'], $r['category'], $r['feeType'], $r['session'], $r['invoiceNumber'], $r['payer'], $r['email'], $r['matricNumber'], $r['amount'], $r['status']]);
                    }
                });
                fclose($out);
            }, $file, ['Content-Type' => 'text/csv']);
        }

        $groups = (clone $query)
            ->selectRaw("COALESCE(fee_types.category, 'UNCATEGORISED') as category, fee_types.id as fee_type_id, fee_types.name as fee_name, COUNT(*) as payments, SUM(payments.amount) as total, SUM(CASE WHEN payments.gateway_service_code IS NULL THEN 1 ELSE 0 END) as without_service_code")
            ->groupBy('fee_types.category', 'fee_types.id', 'fee_types.name')
            ->orderBy('category')->orderBy('fee_name')->get();

        $limit = (int) ($f['limit'] ?? 50);
        $page = (clone $query)->select($columns)->orderByDesc('payments.paid_at')->orderByDesc('payments.id')
            ->paginate($limit, ['*'], 'page', (int) ($f['page'] ?? 1));

        return response()->json(['data' => [
            'categories' => $groups->groupBy('category')->map(fn ($rows, $cat) => [
                'category' => $cat,
                'payments' => (int) $rows->sum('payments'),
                'total' => number_format((float) $rows->sum('total'), 2, '.', ''),
                'feeTypes' => $rows->map(fn ($r) => [
                    'feeTypeId' => $r->fee_type_id !== null ? (int) $r->fee_type_id : null,
                    'name' => $r->fee_name,
                    'payments' => (int) $r->payments,
                    'total' => number_format((float) $r->total, 2, '.', ''),
                    'withoutServiceCode' => (int) $r->without_service_code,
                ])->values()->all(),
            ])->values()->all(),
            'totals' => [
                'payments' => (int) $groups->sum('payments'),
                'total' => number_format((float) $groups->sum('total'), 2, '.', ''),
                'withoutServiceCode' => (int) $groups->sum('without_service_code'),
            ],
            'rows' => collect($page->items())->map($row)->values()->all(),
        ], 'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'limit' => $page->perPage(), 'totalPages' => $page->lastPage()]]);
    }

    /** A33 — keeps invoices whose major program (the student's program's, else the fee type's own) is in scope. */
    private function scopeInvoices($query, \App\Models\User $user, Request $request): void
    {
        $ids = $this->resolveMajorProgramScopeIds($user, $request);
        if ($ids !== null) {
            $query->where($this->invoiceScope($ids));
        }
    }

    /** @param list<int> $ids */
    private function invoiceScope(array $ids): \Closure
    {
        return fn ($q) => $q->where(function ($w) use ($ids) {
            $w->whereHas('student.program', fn ($p) => $p->whereIn('major_program_id', $ids ?: [0]))
                ->orWhere(fn ($n) => $n->whereDoesntHave('student')->whereHas('feeType', fn ($f) => $f->whereIn('major_program_id', $ids ?: [0])));
        });
    }

    private function applyFilters($query, Request $request): void
    {
        if ($request->filled('sessionId')) {
            $query->where('session_id', $request->input('sessionId'));
        }

        if ($request->filled('feeTypeId')) {
            $query->where('fee_type_id', $request->input('feeTypeId'));
        }

        if ($request->filled('facultyName')) {
            $facultyName = $request->input('facultyName');
            $query->whereHas('student.program.department.faculty', fn($q) => $q->where('name', $facultyName));
        }

        if ($request->filled('departmentName')) {
            $departmentName = $request->input('departmentName');
            $query->whereHas('student.program.department', fn($q) => $q->where('name', $departmentName));
        }
    }
}
