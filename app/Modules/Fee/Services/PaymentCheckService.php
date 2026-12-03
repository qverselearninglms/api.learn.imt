<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use Throwable;

/**
 * Payment checks (super admin, 2026-11-18):
 *  - every gateway payment is looked up at the gateway (Credo live), and the
 *    answer stored on the payment: CONFIRMED, AMOUNT_MISMATCH, NOT_PAID,
 *    NOT_FOUND, ERROR; payments with no gateway receipt (LEGACY adjustments,
 *    bank transfers) are NOT_CHECKABLE;
 *  - test-mode payments (made against the demo checkout) can be deleted; the
 *    invoice's paid amount and status are recomputed from what is left.
 */
final class PaymentCheckService
{
    public const FILTERS = ['test', 'unchecked', 'problems', 'confirmed', 'not_checkable', 'needs_reference', 'all'];

    /** Old-portal adjustments with no Credo payment found yet (2026-11-19): Bursary adds the reference or confirms them. */
    private const UNMATCHED = ['NOT_CHECKABLE', 'NOT_FOUND', 'NOT_PAID'];

    public function __construct(private readonly PaymentGatewayResolver $resolver, private readonly AuditService $audit)
    {
    }

    public function summary(): array
    {
        $base = fn () => Payment::query()->whereIn('status', ['COMPLETED', 'REVIEW']);

        return [
            'test' => Payment::query()->where('is_test_mode', true)->count(),
            'unchecked' => $base()->where('is_test_mode', false)->whereNull('gateway_check_status')->count(),
            'confirmed' => $base()->where('gateway_check_status', 'CONFIRMED')->count(),
            'problems' => $base()->whereIn('gateway_check_status', ['AMOUNT_MISMATCH', 'NOT_PAID', 'NOT_FOUND', 'ERROR'])->count(),
            'notCheckable' => $base()->where('gateway_check_status', 'NOT_CHECKABLE')->count(),
            'needsReference' => $base()->where('gateway', 'LEGACY')->whereIn('gateway_check_status', self::UNMATCHED)->count(),
            'byProblem' => $base()->whereIn('gateway_check_status', ['AMOUNT_MISMATCH', 'NOT_PAID', 'NOT_FOUND', 'ERROR'])
                ->groupBy('gateway_check_status')->selectRaw('gateway_check_status, COUNT(*) n')->pluck('n', 'gateway_check_status'),
        ];
    }

    public function list(string $filter, int $page, ?string $search): array
    {
        $q = Payment::query()->with(['invoice.feeType', 'invoice.user'])->orderByDesc('id');
        match ($filter) {
            'test' => $q->where('is_test_mode', true),
            'unchecked' => $q->whereIn('status', ['COMPLETED', 'REVIEW'])->where('is_test_mode', false)->whereNull('gateway_check_status'),
            'problems' => $q->whereIn('status', ['COMPLETED', 'REVIEW'])->whereIn('gateway_check_status', ['AMOUNT_MISMATCH', 'NOT_PAID', 'NOT_FOUND', 'ERROR']),
            'confirmed' => $q->where('gateway_check_status', 'CONFIRMED'),
            'not_checkable' => $q->where('gateway_check_status', 'NOT_CHECKABLE'),
            'needs_reference' => $q->whereIn('status', ['COMPLETED', 'REVIEW'])->where('gateway', 'LEGACY')->whereIn('gateway_check_status', self::UNMATCHED),
            default => $q,
        };
        if ($search !== null && $search !== '') {
            $term = '%' . $search . '%';
            $q->where(fn ($w) => $w->where('reference_number', 'like', $term)->orWhere('gateway_transaction_id', 'like', $term)
                ->orWhereHas('invoice.user', fn ($u) => $u->where('email', 'like', $term)->orWhere('first_name', 'like', $term)->orWhere('last_name', 'like', $term)));
        }
        $p = $q->paginate(50, ['*'], 'page', $page);

        return [
            'data' => collect($p->items())->map(fn (Payment $x) => $this->row($x))->all(),
            'meta' => ['page' => $p->currentPage(), 'lastPage' => $p->lastPage(), 'total' => $p->total()],
        ];
    }

    private function row(Payment $p): array
    {
        $u = $p->invoice?->user;

        return [
            'id' => $p->id,
            'reference' => $p->reference_number,
            'gatewayReference' => $p->gateway_transaction_id,
            'gateway' => $p->gateway,
            'method' => $p->method,
            'amount' => (float) $p->amount,
            'status' => $p->status,
            'isTest' => (bool) $p->is_test_mode,
            'source' => $p->verified_via === 'LEGACY_IMPORT' ? 'OLD_PORTAL' : 'THIS_PORTAL',
            'paidAt' => optional($p->paid_at)->toIso8601String(),
            'payer' => $u ? ['id' => $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'email' => $u->email] : null,
            'fee' => $p->invoice?->feeType?->name,
            'session' => $p->session_id !== null ? ['id' => (int) $p->session_id, 'name' => $p->session?->name] : null,
            'sessionSource' => $p->session_source,
            'invoice' => $p->invoice ? ['id' => $p->invoice->id, 'status' => $p->invoice->status, 'amount' => (float) $p->invoice->amount, 'amountPaid' => (float) $p->invoice->amount_paid] : null,
            'check' => [
                'status' => $p->gateway_check_status,
                'message' => $p->gateway_check_message,
                // Confirmed by hand on this page, not by Credo (2026-11-25): can be undone.
                'manual' => $p->gateway_check_status === 'CONFIRMED' && str_starts_with((string) $p->gateway_check_message, 'Confirmed by '),
                'gatewayAmount' => $p->gateway_check_amount !== null ? (float) $p->gateway_check_amount : null,
                'checkedAt' => $p->gateway_checked_at ? \Illuminate\Support\Carbon::parse($p->gateway_checked_at)->toIso8601String() : null,
            ],
        ];
    }

    /** Ask the gateway about one payment and store the answer. */
    public function check(Payment $p): array
    {
        [$status, $message, $amount, $foundReference] = $this->ask($p) + [3 => null];
        // An old-portal adjustment matched to a real Credo payment keeps that reference.
        if ($foundReference !== null) {
            DB::table('payments')->where('id', $p->id)->update(['gateway_transaction_id' => mb_substr($foundReference, 0, 100)]);
        }
        // Credo confirms the full amount but the payment is still waiting or
        // held for an amount mismatch: finish it through the normal verify,
        // so the invoice is paid and the applicant moves on (2026-11-18).
        if ($status === 'CONFIRMED' && ($p->status === 'PENDING' || ($p->status === 'REVIEW' && $p->review_reason === 'AMOUNT_MISMATCH'))) {
            if ($p->status === 'REVIEW') {
                DB::table('payments')->where('id', $p->id)->where('status', 'REVIEW')->update(['status' => 'PENDING', 'review_reason' => null]);
            }
            try {
                app(PaymentService::class)->verifyPayment($p->reference_number, [], null, 'payment_check');
                $message .= ' Payment completed.';
            } catch (Throwable $e) {
                $message .= ' Could not complete it: ' . $e->getMessage();
            }
            $p->refresh();
        }
        DB::table('payments')->where('id', $p->id)->update([
            'gateway_check_status' => $status,
            'gateway_check_message' => mb_substr($message, 0, 500),
            'gateway_check_amount' => $amount,
            'gateway_checked_at' => now(),
        ]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    /**
     * Ask Credo about each reference the payment carries (its Credo
     * transaction reference, then its own reference). A success confirms it
     * (and keeps that reference); a known but unpaid one is NOT_PAID; none
     * known is NOT_FOUND.
     *
     * @return array{0: string, 1: string, 2: ?float, 3?: ?string}
     */
    private function askCredoAnyReference(Payment $p): array
    {
        $refs = array_values(array_unique(array_filter([trim((string) $p->gateway_transaction_id), trim((string) $p->reference_number)])));
        if ($refs === []) {
            return ['NOT_CHECKABLE', 'No reference stored.', null];
        }
        try {
            $credo = $this->credo();
        } catch (Throwable $e) {
            return ['ERROR', 'Could not ask Credo: ' . $e->getMessage(), null];
        }
        $notPaid = null;
        $unknown = [];
        foreach ($refs as $ref) {
            try {
                $r = $credo->verifyTransaction($ref);
            } catch (GatewayHttpException $e) {
                if ($e->isAuthFailure() || $e->status >= 500) {
                    return ['ERROR', 'Could not ask Credo: ' . ($e->gatewayMessage ?: $e->getMessage()), null];
                }
                $unknown[] = $ref;

                continue;
            } catch (Throwable $e) {
                return ['ERROR', 'Could not ask Credo: ' . $e->getMessage(), null];
            }
            $amount = isset($r['amount']) ? (float) $r['amount'] : null;
            if ($r['status'] === 'success') {
                if ($amount !== null && $amount + 0.01 < (float) $p->amount) {
                    return ['AMOUNT_MISMATCH', "Paid at Credo ($ref): ₦" . number_format($amount, 2) . '; recorded here: ₦' . number_format((float) $p->amount, 2) . '.', $amount, $ref];
                }

                return ['CONFIRMED', "Paid at Credo ($ref" . ($amount !== null ? ', ₦' . number_format($amount, 2) : '') . ').', $amount, $ref];
            }
            $notPaid ??= ['NOT_PAID', "Credo says $ref is {$r['status']}" . (! empty($r['message']) ? " ({$r['message']})" : '') . ', but it is recorded here as paid.', $amount];
        }

        return $notPaid ?? ['NOT_FOUND', 'Credo has no payment with ' . implode(' or ', $unknown) . '.', null];
    }

    /** @return array{0: string, 1: string, 2: ?float} */
    private function ask(Payment $p): array
    {
        if ($p->is_test_mode) {
            return ['NOT_CHECKABLE', 'Test payment (demo checkout, no real money). Delete it.', null];
        }
        if (strtoupper((string) $p->gateway) === 'LEGACY') {
            return $this->askLegacy($p);
        }
        // Every payment is checked with Credo (2026-12-02): cards, bank
        // transfers and imports from the old portal or the Credo export all
        // went through Credo, whatever their method or gateway says. Each
        // reference the payment carries is tried.
        if ($p->gateway === null || strtolower((string) $p->gateway) === PaymentGatewayResolver::CREDO) {
            return $this->askCredoAnyReference($p);
        }
        // Old-portal imports keep the real Credo reference here; ours use the reference itself.
        $reference = trim((string) ($p->gateway_transaction_id ?: $p->reference_number));
        if ($reference === '') {
            return ['NOT_CHECKABLE', 'No gateway reference stored.', null];
        }
        try {
            $client = strtolower((string) $p->gateway) === PaymentGatewayResolver::CREDO && ($p->gateway_id === null || $p->verified_via === 'LEGACY_IMPORT')
                ? $this->credo()
                : $this->resolver->resolveForPayment($p);
            $r = $client->verifyTransaction($reference, $p->method);
        } catch (GatewayHttpException $e) {
            return $e->status === 404 || ($e->status >= 400 && $e->status < 500 && ! $e->isAuthFailure())
                ? ['NOT_FOUND', "The gateway has no payment with reference $reference (HTTP {$e->status}" . ($e->gatewayMessage ? ": {$e->gatewayMessage}" : '') . ').', null]
                : ['ERROR', 'Could not ask the gateway: ' . ($e->gatewayMessage ?: $e->getMessage()), null];
        } catch (Throwable $e) {
            return ['ERROR', 'Could not ask the gateway: ' . $e->getMessage(), null];
        }
        $gwAmount = isset($r['amount']) ? (float) $r['amount'] : null;
        if ($r['status'] !== 'success') {
            return ['NOT_PAID', "The gateway says this payment is {$r['status']}" . (! empty($r['message']) ? " ({$r['message']})" : '') . ', but it is recorded here as paid.', $gwAmount];
        }
        // More is fine (the payer may carry Credo's charge); less is not. Same rule as PaymentService.
        if ($gwAmount !== null && $gwAmount + 0.01 < (float) $p->amount) {
            return ['AMOUNT_MISMATCH', 'Paid at the gateway: ₦' . number_format($gwAmount, 2) . '; recorded here: ₦' . number_format((float) $p->amount, 2) . '.', $gwAmount];
        }

        return ['CONFIRMED', 'Paid at the gateway' . ($gwAmount !== null ? ' (₦' . number_format($gwAmount, 2) . ')' : '') . '.', $gwAmount];
    }

    /**
     * An old-portal adjustment (the old portal said "paid" but had no paid
     * Credo receipt, 2026-11-19): the person's old Credo attempts for the
     * same fee are still archived (legacy_credo_payments, any status - the
     * old portal often never marked a successful payment as paid) and the
     * application_payments row kept its application-fee reference. Each one
     * is looked up at Credo; the first Credo calls paid confirms the
     * adjustment and its details are shown.
     *
     * @return array{0: string, 1: string, 2: ?float, 3?: ?string}
     */
    private function askLegacy(Payment $p): array
    {
        // A reference Bursary entered (or one matched before) is the one to check.
        $stored = trim((string) $p->gateway_transaction_id);
        if ($stored !== '' && $stored !== $p->reference_number) {
            $found = ['refs' => [$stored], 'used' => [], 'searched' => "the reference $stored"];
        } else {
            $found = $this->legacyReferences($p);
        }
        $refs = $found['refs'];
        if ($refs === []) {
            if ($found['used'] !== []) {
                $sum = array_sum(array_column($found['used'], 'amount'));
                $list = implode(', ', array_map(fn ($u) => $u['ref'] . ' (₦' . number_format($u['amount'], 2) . ')', $found['used']));

                return ['NOT_CHECKABLE', "Old-portal adjustment: this person's Credo receipts for this fee ($list, ₦" . number_format($sum, 2) . ' in all) are already counted as their own payments here and can be checked on those rows. This ₦' . number_format((float) $p->amount, 2) . ' is what the old portal says was paid beyond them, with no Credo receipt. Bursary confirms it against the bank statement.', null];
            }

            return ['NOT_CHECKABLE', "Old-portal adjustment: no Credo reference for this person and fee in the old records (searched {$found['searched']}). Bursary confirms it against the bank statement.", null];
        }
        try {
            $credo = $this->credo();
        } catch (Throwable $e) {
            return ['ERROR', 'Could not ask Credo: ' . $e->getMessage(), null];
        }
        $seen = [];
        foreach ($refs as $ref) {
            try {
                $r = $credo->verifyTransaction($ref);
            } catch (GatewayHttpException $e) {
                if ($e->isAuthFailure() || $e->status >= 500) {
                    return ['ERROR', 'Could not ask Credo: ' . ($e->gatewayMessage ?: $e->getMessage()), null];
                }
                $seen[] = "$ref: unknown to Credo";

                continue;
            } catch (Throwable $e) {
                return ['ERROR', 'Could not ask Credo: ' . $e->getMessage(), null];
            }
            $amount = isset($r['amount']) ? (float) $r['amount'] : null;
            if ($r['status'] === 'success') {
                $g = is_array($r['gatewayResponse'] ?? null) ? $r['gatewayResponse'] : [];
                $when = $g['transactionDate'] ?? $g['transDate'] ?? $g['paymentDate'] ?? $g['createdAt'] ?? null;
                $details = array_filter([
                    "reference $ref",
                    $amount !== null ? '₦' . number_format($amount, 2) : null,
                    $when ? "on $when" : null,
                    ! empty($g['customerEmail'] ?? $g['customerId'] ?? null) ? 'by ' . ($g['customerEmail'] ?? $g['customerId']) : null,
                    ! empty($r['message']) ? "({$r['message']})" : null,
                ]);
                $short = $amount !== null && $amount + 0.01 < (float) $p->amount ? ' Less than the ₦' . number_format((float) $p->amount, 2) . ' credited; Bursary should confirm the rest.' : '';

                return [$amount !== null && $amount + 0.01 < (float) $p->amount ? 'AMOUNT_MISMATCH' : 'CONFIRMED', 'Found at Credo: ' . implode(', ', $details) . '.' . $short, $amount, $ref];
            }
            $seen[] = "$ref: {$r['status']}" . (! empty($r['message']) ? " ({$r['message']})" : '');
        }
        $allUnknown = collect($seen)->every(fn ($s) => str_ends_with($s, 'unknown to Credo'));

        return [$allUnknown ? 'NOT_FOUND' : 'NOT_PAID', 'Old-portal adjustment: none of the old Credo references is a paid payment at Credo (' . implode('; ', $seen) . '). Bursary confirms it against the bank statement.', null];
    }

    /**
     * The person's old Credo references for this fee (2026-11-19, widened):
     * the old applicant rows are found through the id map, the adjustment's
     * own row, and any other old applicant row with the same email or reg
     * number (duplicates merged away by the migration still own their
     * payment_logs). References already credited as their own payment here
     * are reported, not looked up again.
     *
     * @return array{refs: list<string>, used: list<array{ref: string, amount: float}>, searched: string}
     */
    private function legacyReferences(Payment $p): array
    {
        $none = ['refs' => [], 'used' => [], 'searched' => 'no invoice'];
        $p->loadMissing('invoice.user');
        $invoice = $p->invoice;
        if ($invoice === null) {
            return $none;
        }
        $category = match (true) {
            str_contains((string) $invoice->invoice_number, '-APP-') => 'APPLICATION',
            str_contains((string) $invoice->invoice_number, '-ACC-') => 'ACCEPTANCE',
            str_contains((string) $invoice->invoice_number, '-TUI-') => 'TUITION',
            default => null,
        };
        // LEGACY-ADJ-{invoice}-{a|u}{old row id}: a = application_payments, u = users.
        $rowTable = $rowId = null;
        if (preg_match('/^LEGACY-ADJ-\d+-([au])(\d+)$/', (string) $p->reference_number, $m)) {
            [$rowTable, $rowId] = [$m[1] === 'a' ? 'application_payments' : 'users', $m[2]];
        }
        $user = $invoice->user;
        $emails = array_values(array_filter(array_unique([strtolower((string) $user?->email)])));
        $regNumbers = DB::table('students')->where('user_id', $invoice->user_id)->pluck('matric_number')->filter()->all();
        if ($user?->username) {
            $regNumbers[] = $user->username;
        }
        // The old row's own email / reg number too (the new account may have another email).
        if ($rowTable !== null) {
            $own = json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', $rowTable)->where('legacy_id', (string) $rowId)->value('data'), true) ?: [];
            if (! empty($own['email'])) {
                $emails[] = strtolower(trim((string) $own['email']));
            }
            if (! empty($own['reg_number'])) {
                $regNumbers[] = trim((string) $own['reg_number']);
            }
        }
        $emails = array_values(array_unique(array_filter($emails)));
        $regNumbers = array_values(array_unique(array_filter($regNumbers)));

        $appIds = DB::table('legacy_id_map')->where('entity', 'user')->where('legacy_table', 'application_payments')
            ->where('new_id', $invoice->user_id)->pluck('legacy_id')->map(fn ($v) => (string) $v)->all();
        if ($rowTable === 'application_payments') {
            $appIds[] = (string) $rowId;
        }
        if ($emails !== [] || $regNumbers !== []) {
            $q = DB::table('legacy_archive_rows')->where('legacy_table', 'application_payments')->where(function ($w) use ($emails, $regNumbers) {
                foreach ($emails as $e) {
                    $w->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(data, '$.email'))) = ?", [$e]);
                }
                foreach ($regNumbers as $r) {
                    $w->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(data, '$.reg_number')) = ?", [$r]);
                }
            });
            $appIds = array_merge($appIds, $q->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());
        }
        $appIds = array_values(array_unique($appIds));

        $refs = [];
        // The old applicant rows' own application-fee reference.
        if ($category === null || $category === 'APPLICATION') {
            foreach (DB::table('legacy_archive_rows')->where('legacy_table', 'application_payments')->whereIn('legacy_id', $appIds)->pluck('data') as $json) {
                $ref = trim((string) (json_decode((string) $json, true)['reference'] ?? ''));
                if ($ref !== '') {
                    $refs[] = $ref;
                }
            }
        }
        $q = DB::table('legacy_credo_payments')->where('reference', '!=', '')
            ->where(function ($w) use ($appIds, $invoice, $regNumbers, $emails) {
                $w->where('user_id', $invoice->user_id);
                if ($appIds !== []) {
                    $w->orWhere(fn ($x) => $x->where('source_table', 'payment_logs')->whereIn('legacy_user_id', $appIds));
                }
                if ($regNumbers !== []) {
                    $w->orWhere(fn ($x) => $x->where('source_table', 'enrollments')->whereIn('legacy_reg_number', $regNumbers));
                }
                foreach ($emails as $e) {
                    $w->orWhere(fn ($x) => $x->where('source_table', 'enrollments')->whereRaw('LOWER(legacy_email) = ?', [$e]));
                }
            });
        if ($category !== null) {
            $q->where(fn ($w) => $w->where('fee_category', $category)->orWhereNull('fee_category'));
        }
        foreach ($q->orderByDesc('legacy_created_at')->limit(15)->pluck('reference') as $ref) {
            $refs[] = trim((string) $ref);
        }
        $refs = array_values(array_unique(array_filter($refs)));

        // Already credited here as their own payment: reported, not reused.
        $used = DB::table('payments')->whereIn('gateway_transaction_id', $refs)->where('id', '!=', $p->id)->get(['gateway_transaction_id', 'amount']);
        $usedRefs = $used->pluck('gateway_transaction_id')->map(fn ($v) => strtolower((string) $v))->all();

        return [
            'refs' => array_values(array_slice(array_filter($refs, fn ($r) => ! in_array(strtolower($r), $usedRefs, true)), 0, 8)),
            'used' => $used->map(fn ($u) => ['ref' => (string) $u->gateway_transaction_id, 'amount' => (float) $u->amount])->values()->all(),
            'searched' => 'old applicant rows ' . ($appIds === [] ? 'none' : '#' . implode(', #', $appIds))
                . ($regNumbers !== [] ? '; reg ' . implode(', ', $regNumbers) : '')
                . ($emails !== [] ? '; email ' . implode(', ', $emails) : ''),
        ];
    }

    /**
     * Bursary enters the old-portal Credo reference for an adjustment whose
     * reference could not be found (2026-11-19); it is saved and checked at
     * Credo straight away.
     */
    public function setReference(Payment $p, string $reference, User $actor): array
    {
        $reference = trim($reference);
        // Any payment can take the Credo transaction reference (2026-12-02),
        // e.g. one imported with only its payment reference.
        $other = Payment::query()->where('id', '!=', $p->id)
            ->where(fn ($w) => $w->where('gateway_transaction_id', $reference)->orWhere('reference_number', $reference))
            ->first(['id', 'reference_number', 'amount']);
        if ($other !== null) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, "This reference is already counted as payment {$other->reference_number} (₦" . number_format((float) $other->amount, 2) . '). Counting it again would credit the same money twice.');
        }
        $old = $p->gateway_transaction_id;
        DB::table('payments')->where('id', $p->id)->update(['gateway_transaction_id' => mb_substr($reference, 0, 100)]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Payment', 'entityId' => $p->id, 'oldValues' => ['gatewayTransactionId' => $old], 'newValues' => ['gatewayTransactionId' => $reference, 'via' => 'payment_checks_reference']]);

        return $this->check($p->fresh());
    }

    /** Bursary confirmed it against the bank statement: the row is closed with their note. */
    /**
     * Undo a confirmation made by hand on this page (2026-11-25): the
     * payment goes back to the check status it had before, so "Check all
     * with Credo" looks it up again. A Credo confirmation can't be undone.
     */
    public function undoManualConfirmation(Payment $p, ?string $reason, User $actor): array
    {
        $log = DB::table('audit_logs')->where('entity_type', 'Payment')->where('entity_id', $p->id)->where('action', 'UPDATE')
            ->where('new_values', 'like', '%"payment_checks_manual"%')->orderByDesc('id')->first();
        if ($p->gateway_check_status !== 'CONFIRMED' || $log === null || ! str_starts_with((string) $p->gateway_check_message, 'Confirmed by ')) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'Only a confirmation made by hand on this page can be undone.');
        }
        $previous = (json_decode((string) $log->old_values, true) ?: [])['gatewayCheckStatus'] ?? null;
        $who = trim("{$actor->first_name} {$actor->last_name}") ?: $actor->email;
        DB::table('payments')->where('id', $p->id)->update([
            'gateway_check_status' => $previous,
            'gateway_check_message' => $previous === null ? null : mb_substr("Confirmation undone by $who on " . now()->format('j M Y') . ($reason ? ": $reason" : '.') . ' Check it with Credo again.', 0, 500),
            'gateway_checked_at' => $previous === null ? null : now(),
        ]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => ['gatewayCheckStatus' => 'CONFIRMED', 'message' => $p->gateway_check_message],
            'newValues' => ['gatewayCheckStatus' => $previous, 'reason' => $reason, 'via' => 'payment_checks_manual_undo']]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    /**
     * Set the session a payment belongs to by hand (2026-11-25); null hands
     * it back to the automatic rule (the session containing its date).
     */
    public function setSession(Payment $p, ?int $sessionId, User $actor): array
    {
        $old = ['sessionId' => $p->session_id, 'source' => $p->session_source];
        if ($sessionId === null) {
            $p->session_source = null;
            $p->session_id = null; // the saving hook works it out again
        } else {
            $p->session_id = $sessionId;
            $p->session_source = 'ADMIN';
        }
        $p->save();
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => $old, 'newValues' => ['sessionId' => $p->session_id, 'source' => $p->session_source]]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    public function confirmManually(Payment $p, string $note, User $actor): array
    {
        if ($p->gateway_check_status === 'CONFIRMED') {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'This payment is already confirmed.');
        }
        $who = trim("{$actor->first_name} {$actor->last_name}") ?: $actor->email;
        $previous = $p->gateway_check_status;
        DB::table('payments')->where('id', $p->id)->update([
            'gateway_check_status' => 'CONFIRMED',
            'gateway_check_message' => mb_substr("Confirmed by $who on " . now()->format('j M Y') . ": $note", 0, 500),
            'gateway_checked_at' => now(),
        ]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Payment', 'entityId' => $p->id, 'oldValues' => ['gatewayCheckStatus' => $previous], 'newValues' => ['gatewayCheckStatus' => 'CONFIRMED', 'note' => $note, 'via' => 'payment_checks_manual']]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    /**
     * After a fresh import of the old payment_logs (2026-11-19): every
     * old-portal adjustment still without a Credo match goes back to "not
     * checked", so "Check all with Credo" looks each one up again with the
     * new references. Confirmed rows and Bursary's own confirmations stay.
     */
    public function resetUnmatchedLegacy(User $actor): int
    {
        $ids = Payment::query()->whereIn('status', ['COMPLETED', 'REVIEW'])
            ->where(fn ($q) => $q->where(fn ($l) => $l->where('gateway', 'LEGACY')->whereIn('gateway_check_status', self::UNMATCHED))
                ->orWhere('gateway_check_status', 'ERROR'))   // could not reach the gateway last time: try again
            ->pluck('id')->all();
        if ($ids !== []) {
            DB::table('payments')->whereIn('id', $ids)->update(['gateway_check_status' => null, 'gateway_check_message' => null, 'gateway_check_amount' => null, 'gateway_checked_at' => null]);
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Payment', 'entityId' => null, 'newValues' => ['via' => 'payment_checks_recheck_unmatched_legacy', 'count' => count($ids)]]);

        return count($ids);
    }

    private ?PaymentGatewayContract $credoClient = null;

    private ?string $credoSource = null;

    /**
     * The Credo client for checks (2026-11-19): every payment being checked
     * was made live, so the live keys are used - a Credo gateway row on the
     * live API with a secret key (enabled first, newest first), else the
     * Credo settings. Never a test-mode row, which knows no live payment.
     */
    public function credo(): PaymentGatewayContract
    {
        if ($this->credoClient !== null) {
            return $this->credoClient;
        }
        $rows = \Illuminate\Support\Facades\Schema::hasTable('payment_gateways')
            ? PaymentGateway::query()->where('provider', PaymentGatewayResolver::CREDO)->orderByDesc('is_enabled')->orderByDesc('id')->get()
            : collect();
        $live = $rows->first(fn (PaymentGateway $g) => $g->effectiveEnvironment() === 'LIVE' && trim((string) $g->credentialValue('secret_key')) !== '');
        if ($live !== null) {
            $this->credoSource = "the \"{$live->display_name}\" Credo gateway (live)";

            return $this->credoClient = $this->resolver->resolveGateway($live);
        }
        $settingsKey = trim((string) \App\Models\Configuration\Setting::query()->where('group', 'credo')->where('key', 'credo_secret_key')->value('value'));
        if ($settingsKey !== '') {
            $this->credoSource = 'the Credo settings';

            return $this->credoClient = new CredoGatewayClient();
        }
        $test = $rows->first(fn (PaymentGateway $g) => trim((string) $g->credentialValue('secret_key')) !== '');
        $this->credoSource = $test !== null
            ? "the \"{$test->display_name}\" Credo gateway, which is in TEST mode: it cannot see live payments. Add the live secret key on Payment Gateways"
            : ($rows->isEmpty() ? 'nothing' : 'the Credo gateway');

        return $this->credoClient = $this->resolver->resolve(PaymentGatewayResolver::CREDO);
    }

    /**
     * Can Credo be reached with the live key? Asks Credo about a reference
     * that does not exist: "not found" means Credo answered and accepted the
     * key.
     *
     * @return array{ok: bool, message: string, source: string}
     */
    public function credoStatus(): array
    {
        $client = $this->credo();
        $source = (string) $this->credoSource;
        if (str_contains($source, 'TEST mode')) {
            return ['ok' => false, 'message' => "Only a test-mode Credo key is set up ($source).", 'source' => $source];
        }
        try {
            $client->verifyTransaction('ESUT-CONNECTION-CHECK-' . now()->format('YmdHis'));

            return ['ok' => true, 'message' => "Credo answered (using $source).", 'source' => $source];
        } catch (GatewayHttpException $e) {
            $why = match (true) {
                $e->status === 401 => 'Credo refused the secret key (HTTP 401). Check the live secret key on Payment Gateways.',
                $e->status === 403 => 'Credo blocked the request (HTTP 403' . ($e->gatewayMessage ? ": {$e->gatewayMessage}" : '') . '). If the key is right, Credo is blocking this server\'s address: ask Credo support to allow it.',
                $e->status >= 500 => 'Credo did not answer (' . ($e->status === 504 ? 'no connection' : "HTTP {$e->status}") . '). Try again in a few minutes.',
                default => null,
            };

            return $why === null
                ? ['ok' => true, 'message' => "Credo answered (using $source).", 'source' => $source]
                : ['ok' => false, 'message' => $why, 'source' => $source];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $source === 'nothing' ? 'No Credo secret key is set up. Add the live Credo gateway on Payment Gateways.' : $e->getMessage(), 'source' => $source];
        }
    }

    /** Checks the next $limit unchecked payments; returns how many were checked. */
    public function checkBatch(int $limit = 50): array
    {
        // Credo first (2026-11-19): when it cannot be reached, stop with the
        // reason instead of marking every payment "Could not check".
        $needsCredo = Payment::query()->whereIn('status', ['COMPLETED', 'REVIEW'])->whereNull('gateway_check_status')->where('is_test_mode', false)
            ->where(fn ($q) => $q->whereIn('gateway', ['credo', 'CREDO', 'LEGACY']))->exists();
        if ($needsCredo) {
            $status = $this->credoStatus();
            abort_unless($status['ok'], 503, 'Credo could not be reached, so nothing was checked: ' . $status['message']);
        }

        $done = ['checked' => 0, 'byStatus' => []];
        foreach (Payment::query()->whereIn('status', ['COMPLETED', 'REVIEW'])->whereNull('gateway_check_status')->orderBy('id')->limit($limit)->get() as $p) {
            $row = $this->check($p);
            $done['checked']++;
            $s = $row['check']['status'];
            $done['byStatus'][$s] = ($done['byStatus'][$s] ?? 0) + 1;
        }
        $done['remaining'] = Payment::query()->whereIn('status', ['COMPLETED', 'REVIEW'])->whereNull('gateway_check_status')->count();

        return $done;
    }

    /** Deletes one test payment and puts its invoice back. */
    public function deleteTest(Payment $p, User $actor): string
    {
        if (! $p->is_test_mode) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'Only test payments can be deleted here. Real payments are refunded, never deleted.');
        }
        $invoiceId = $p->invoice_id;
        DB::transaction(function () use ($p, $invoiceId) {
            $p->delete();
            if ($invoiceId !== null) {
                self::recompute($invoiceId);
            }
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => ['reference' => $p->reference_number, 'amount' => (float) $p->amount, 'status' => $p->status, 'invoiceId' => $invoiceId, 'isTestMode' => true],
            'newValues' => ['source' => 'PAYMENT_CHECKS_DELETE_TEST']]);

        return "Test payment {$p->reference_number} (₦" . number_format((float) $p->amount) . ') deleted' . ($invoiceId ? "; invoice #$invoiceId updated." : '.');
    }

    /**
     * Delete a payment (2026-11-26, super admin, from the payments list): its
     * invoice is recalculated, an old-portal receipt it came from goes back to
     * the archive, a Credo-audit "added" decision is cleared (so the line shows
     * as missing again), and the reason is kept in the audit trail.
     */
    public function deletePayment(Payment $p, string $reason, User $actor): string
    {
        $invoiceId = $p->invoice_id;
        $old = $p->only(['reference_number', 'gateway_transaction_id', 'amount', 'status', 'method', 'gateway', 'paid_at', 'session_id', 'verified_via', 'is_test_mode']);
        DB::transaction(function () use ($p, $invoiceId) {
            if (\Illuminate\Support\Facades\Schema::hasTable('legacy_credo_payments')) {
                DB::table('legacy_credo_payments')->where('payment_id', $p->id)->update(['payment_id' => null, 'invoice_id' => null, 'import_status' => 'ARCHIVED', 'updated_at' => now()]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('legacy_id_map')) {
                DB::table('legacy_id_map')->where('entity', 'payment')->where('new_id', $p->id)->delete();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('credo_export_decisions')) {
                DB::table('credo_export_decisions')->where('payment_id', $p->id)->delete();
                DB::table('credo_export_decisions')->where('kind', 'PORTAL_PAYMENT')->where('item_key', (string) $p->id)->delete();
            }
            $p->delete();
            if ($invoiceId !== null) {
                self::recompute((int) $invoiceId);
            }
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => $old + ['invoiceId' => $invoiceId], 'newValues' => ['source' => 'PAYMENTS_LIST_DELETE', 'reason' => $reason]]);

        return "Payment {$p->reference_number} (₦".number_format((float) $p->amount).') deleted'.($invoiceId ? "; invoice #$invoiceId updated." : '.');
    }

    public function deleteAllTest(User $actor): int
    {
        $n = 0;
        foreach (Payment::query()->where('is_test_mode', true)->get() as $p) {
            $this->deleteTest($p, $actor);
            $n++;
        }

        return $n;
    }

    /**
     * Move a payment to the same kind of invoice for another session
     * (2026-11-29), e.g. a 2024/2025 tuition payment the import put on the
     * 2025/2026 invoice. The student's invoice for that fee kind and session
     * is used, or made from that session's fee; both invoices are
     * recalculated and the payment is labelled with the session.
     */
    public function moveToSession(Payment $p, int $sessionId, User $actor): array
    {
        $p->loadMissing('invoice.feeType');
        $from = $p->invoice;
        abort_if($from === null, 422, 'This payment has no invoice.');
        $category = $from->feeType?->category;
        $fromSession = $from->session_id ?? $from->feeType?->session_id;
        abort_if((int) $fromSession === $sessionId, 422, 'The payment is already on that session\'s invoice.');

        $result = DB::transaction(function () use ($p, $from, $category, $sessionId, $actor) {
            $target = Invoice::query()->where('user_id', $from->user_id)->where('status', '!=', 'CANCELLED')->where('id', '!=', $from->id)
                ->whereHas('feeType', fn ($q) => $q->where('category', $category))
                ->where(fn ($q) => $q->where('session_id', $sessionId)->orWhere(fn ($w) => $w->whereNull('session_id')->whereHas('feeType', fn ($f) => $f->where('session_id', $sessionId))))
                ->orderBy('id')->lockForUpdate()->first();
            $created = false;
            if ($target === null) {
                $fee = \App\Models\Payment\FeeType::query()->where('category', $category)->where('session_id', $sessionId)
                    ->where(fn ($q) => $q->whereNull('description')->orWhere('description', '!=', \App\Modules\LegacyMigration\Support\FeeTypes::PLACEHOLDER))
                    ->orderByDesc('is_active')->orderBy('id')->first();
                abort_if($fee === null, 422, "There is no $category fee for that session to make an invoice from.");
                $id = DB::table('invoices')->insertGetId([
                    'user_id' => $from->user_id, 'student_id' => $from->student_id, 'session_id' => $sessionId,
                    'invoice_number' => substr(sprintf('MV-%d-%d-P%d', $from->user_id, $sessionId, $p->id), 0, 30),
                    'fee_type_id' => $fee->id, 'amount' => (float) $fee->amount, 'amount_paid' => 0, 'due_date' => now(), 'status' => 'PENDING',
                    'issued_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $target = Invoice::query()->find($id);
                $created = true;
            }
            $p->forceFill(['invoice_id' => $target->id, 'session_id' => $sessionId, 'session_source' => 'ADMIN'])->save();
            self::recompute($from->id);
            self::recompute($target->id);

            return ['from' => $from->id, 'to' => $target->id, 'created' => $created];
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'MOVE_PAYMENT', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => ['invoiceId' => $result['from']], 'newValues' => ['invoiceId' => $result['to'], 'sessionId' => $sessionId, 'invoiceCreated' => $result['created']]]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    /**
     * Reduce an old-portal adjustment (LEGACY-ADJ) that counts money already
     * counted as real payments (2026-12-01). Only adjustments, never a real
     * payment; to remove one entirely, delete it.
     */
    public function reduceAdjustment(Payment $p, float $amount, string $reason, User $actor): array
    {
        abort_unless(strtoupper((string) $p->gateway) === 'LEGACY' && str_starts_with((string) $p->reference_number, 'LEGACY-ADJ'), 422, 'Only an old-portal adjustment (LEGACY-ADJ) can be reduced.');
        abort_unless($amount > 0 && $amount + 0.005 < (float) $p->amount, 422, 'The new amount must be more than 0 and less than ₦' . number_format((float) $p->amount, 2) . '. To remove it, delete it.');
        $old = (float) $p->amount;
        DB::transaction(function () use ($p, $amount) {
            DB::table('payments')->where('id', $p->id)->update(['amount' => round($amount, 2), 'updated_at' => now()]);
            self::recompute((int) $p->invoice_id);
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'REDUCE_LEGACY_ADJUSTMENT', 'entityType' => 'Payment', 'entityId' => $p->id,
            'oldValues' => ['amount' => $old], 'newValues' => ['amount' => round($amount, 2), 'reason' => $reason]]);

        return $this->row($p->fresh(['invoice.feeType', 'invoice.user']));
    }

    /** Paid amount and status from the invoice's completed payments. */
    public static function recompute(int $invoiceId): void
    {
        $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
        if ($invoice === null || $invoice->status === 'CANCELLED') {
            return;
        }
        $paid = (float) Payment::query()->where('invoice_id', $invoiceId)->where('status', 'COMPLETED')->sum('amount');
        $status = match (true) {
            $paid + 0.005 >= (float) $invoice->amount && $paid > 0 => 'PAID',
            $paid > 0 => 'PARTIALLY_PAID',
            $invoice->due_date !== null && \Illuminate\Support\Carbon::parse($invoice->due_date)->isPast() => 'OVERDUE',
            default => 'PENDING',
        };
        $invoice->forceFill(['amount_paid' => $paid, 'status' => $status])->save();
    }
}
