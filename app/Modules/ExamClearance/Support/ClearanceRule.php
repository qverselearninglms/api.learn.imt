<?php

namespace App\Modules\ExamClearance\Support;

/**
 * The exam clearance rule itself (docs/two-phase-progression/README.md
 * "Exam clearance"), kept free of database access so it can be unit-tested
 * and so the single-student and the whole-semester paths share exactly one
 * implementation — ExamClearanceService only gathers the inputs.
 *
 * Money is handled in kobo (integer cents) so "paid ≥ 50 %" and
 * "fully paid" never wobble on float rounding.
 */
final class ClearanceRule
{
    public const CLEARED = 'CLEARED';
    public const NOT_CLEARED = 'NOT_CLEARED';
    public const OVERRIDDEN = 'OVERRIDDEN';
    public const NOT_APPLICABLE = 'NOT_APPLICABLE';

    public const STATUSES = [self::CLEARED, self::NOT_CLEARED, self::OVERRIDDEN, self::NOT_APPLICABLE];

    /**
     * @param array{enabled: bool, min_percent: int, lms_lock: bool} $policy
     * @param list<array{id: int, invoice_number: string, fee_type: ?string, amount: string|float, amount_paid: string|float|null, status: string}> $sessionInvoices
     *        non-cancelled tuition invoices of the semester's own session
     * @param list<array{id: int, invoice_number: string, fee_type: ?string, session_name: ?string, amount: string|float, amount_paid: string|float|null, status: string}> $priorInvoices
     *        non-cancelled tuition invoices of earlier sessions
     * @param list<array{id: int, name: string, amount: string|float}> $missingFeeTypes
     *        applicable tuition fee types of the session the student has no invoice for yet
     * @return array{status: string, rule: string, required_percent: int, paid_percent: float, session_tuition: array{amount: string, paid: string, balance: string}, amount_to_clear: string, prior_outstanding: list<array<string, mixed>>, reasons: list<array{code: string, message: string}>, lms_locked: bool}
     */
    public static function evaluate(array $policy, bool $isLastSemester, array $sessionInvoices, array $priorInvoices, array $missingFeeTypes, bool $hasOverride): array
    {
        $rule = $isLastSemester ? 'FULL_PAYMENT' : 'PART_PAYMENT';
        $required = $isLastSemester ? 100 : max(1, min(100, (int) $policy['min_percent']));

        $total = 0;
        $paid = 0;
        foreach ($sessionInvoices as $invoice) {
            $total += self::cents($invoice['amount']);
            $paid += self::paidCents($invoice);
        }
        foreach ($missingFeeTypes as $feeType) {
            $total += self::cents($feeType['amount']);
        }

        $priorOutstanding = [];
        $priorBalance = 0;
        foreach ($priorInvoices as $invoice) {
            $balance = self::cents($invoice['amount']) - self::paidCents($invoice);
            if ($balance <= 0) {
                continue;
            }
            $priorBalance += $balance;
            $priorOutstanding[] = [
                'invoice_id' => $invoice['id'],
                'invoice_number' => $invoice['invoice_number'],
                'session_name' => $invoice['session_name'] ?? null,
                'fee_type' => $invoice['fee_type'],
                'balance' => self::money($balance),
            ];
        }

        $needed = (int) ceil($total * $required / 100);
        $shortfall = max(0, $needed - $paid);

        $base = [
            'rule' => $rule,
            'required_percent' => $required,
            'paid_percent' => $total > 0 ? round($paid * 100 / $total, 2) : 100.0,
            'session_tuition' => ['amount' => self::money($total), 'paid' => self::money($paid), 'balance' => self::money(max(0, $total - $paid))],
            'prior_outstanding' => $priorOutstanding,
        ];

        if (! $policy['enabled']) {
            return $base + ['status' => self::NOT_APPLICABLE, 'amount_to_clear' => self::money(0), 'reasons' => [], 'lms_locked' => false];
        }

        $reasons = [];
        if ($priorOutstanding !== []) {
            $reasons[] = ['code' => 'PRIOR_TUITION_OUTSTANDING', 'message' => 'Tuition from an earlier session is still owed (₦' . number_format($priorBalance / 100, 2) . '). It must be paid in full first.'];
        }
        if ($missingFeeTypes !== []) {
            $names = implode(', ', array_map(fn (array $f) => $f['name'], $missingFeeTypes));
            $reasons[] = ['code' => 'TUITION_INVOICE_MISSING', 'message' => "No tuition invoice has been raised yet for: {$names}. Open the fees page to generate it, then pay."];
        }
        if ($shortfall > 0) {
            $reasons[] = $isLastSemester
                ? ['code' => 'TUITION_NOT_FULLY_PAID', 'message' => 'This is the last semester of the session: the session\'s tuition must be fully paid (₦' . number_format($shortfall / 100, 2) . ' left).']
                : ['code' => 'PART_PAYMENT_BELOW_MINIMUM', 'message' => "At least {$required}% of the session's tuition must be paid before the exams (₦" . number_format($shortfall / 100, 2) . ' more).'];
        }

        $cleared = $reasons === [];
        if ($cleared && $sessionInvoices === [] && $missingFeeTypes === []) {
            // Informational only — the status stays CLEARED.
            $reasons[] = ['code' => 'NO_TUITION_DUE', 'message' => 'No tuition is due for this session.'];
        }

        $status = match (true) {
            $hasOverride => self::OVERRIDDEN,
            $cleared => self::CLEARED,
            default => self::NOT_CLEARED,
        };

        return $base + [
            'status' => $status,
            'amount_to_clear' => self::money($status === self::NOT_CLEARED ? $priorBalance + $shortfall : 0),
            'reasons' => $reasons,
            'lms_locked' => $policy['lms_lock'] && $status === self::NOT_CLEARED,
        ];
    }

    /** Whether a status lets the student into the exam (Moodle group membership). */
    public static function allowsExam(string $status): bool
    {
        return $status !== self::NOT_CLEARED;
    }

    /** A waived invoice counts as fully paid; a PAID invoice owes nothing whatever amount_paid says. */
    private static function paidCents(array $invoice): int
    {
        $amount = self::cents($invoice['amount']);
        if (in_array($invoice['status'], ['WAIVED', 'PAID'], true)) {
            return $amount;
        }

        return min($amount, max(0, self::cents($invoice['amount_paid'] ?? 0)));
    }

    private static function cents(string|float|int|null $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
