<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\FeeTypes;
use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 7 - Credo history and "already paid" credit.
 *
 * 1. Every payment_logs row is copied, unchanged, into legacy_credo_payments
 *    (kept forever for reference and disputes).
 * 2. For every migrated person, each fee they paid on the old portal becomes
 *    an invoice on the SAME fee type the app will look up later, with one
 *    COMPLETED payment per Credo receipt (gateway CREDO, verified_via
 *    LEGACY_IMPORT, original Credo reference kept). The invoice is PAID or
 *    PARTIALLY_PAID, so:
 *      - a fully paid fee is never charged again;
 *      - a part-paid tuition shows the real balance, which the student pays
 *        through TransactPay (the only active gateway).
 *    Nothing here calls any payment gateway.
 *
 * 3. The old portal had a second Credo flow, the `enrollments` table
 *    (paying_for / amount / reference / payment_status = 1 when verified).
 *    Those rows are archived too (source_table = enrollments) and their paid
 *    receipts are credited to the person with that reg number (else email),
 *    alongside payment_logs. A reference present in both is counted once.
 *
 * The old portal's own status flags (application/acceptance/tuition
 * _payment_status, tuition_amount_paid) win over missing receipts: a fee
 * marked FULLY_PAID with no Credo receipt still gets a PAID invoice, through
 * a LEGACY adjustment payment, plus a warning for the bursary to review.
 */
class PaymentsStep extends Step
{
    private const PAID_FLAGS = ['FULLY_PAID', 'PART_PAID'];

    private FeeTypes $feeTypes;

    private Lookups $lookups;

    private RunContext $ctx;

    private ?string $currentSession;

    /** @var array<int, Collection> new users.id => paid enrollments receipts */
    private array $enrolmentReceipts = [];

    public function key(): string
    {
        return 'payments';
    }

    public function title(): string
    {
        return 'Payments (Credo history)';
    }

    public function description(): string
    {
        return 'Copies every old Credo payment into a permanent archive, then records each fee people already paid as a paid (or part-paid) invoice, so nobody is charged twice. Part-paid tuition shows the real balance, payable through the default payment gateway. No payment gateway is contacted.';
    }

    public function legacyTables(): array
    {
        return ['payment_logs', 'enrollments'];
    }

    public function entities(): array
    {
        return ['credo_archive', 'invoice', 'payment'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $this->ctx = $ctx;
        $this->lookups = $lookups;
        $this->feeTypes = new FeeTypes($ctx, $lookups);
        $this->currentSession = $this->ctx->currentSession();

        $this->archive();
        $this->archiveEnrollments();
        $this->indexEnrollments();
        $this->creditPeople();
        $this->finishArchive();
    }

    // -------------------------------------------------------------- pre-check

    // ---------------------------------------------------------------- archive

    private function archive(): void
    {
        $types = config('legacy_migration.payment_types');
        $paid = config('legacy_migration.paid_statuses');

        $this->eachLegacy($this->ctx, 'payment_logs', function ($p) use ($types, $paid) {
            if ($this->ctx->isDryRun() ? false : DB::table('legacy_credo_payments')->where('source_table', 'payment_logs')->where('legacy_id', $p->id)->exists()) {
                $this->ctx->skip('credo_archive', 'Already archived in an earlier run (payment_logs table).');

                return;
            }
            $category = $types[Str::lower(trim((string) $p->payment_type))] ?? null;
            $status = match (true) {
                $category === null => 'UNKNOWN_TYPE',
                ! in_array(Str::lower(trim((string) $p->status)), $paid, true) => 'NOT_PAID',
                default => 'ARCHIVED',
            };
            $userId = $this->lookups->userId('application_payments', $p->user_id);

            if (! $this->ctx->isDryRun()) {
                $this->ctx->insert('legacy_credo_payments', [
                    'source_table' => 'payment_logs',
                    'legacy_id' => $p->id,
                    'legacy_user_id' => $p->user_id,
                    'legacy_person_table' => $userId !== null ? 'application_payments' : null,
                    'user_id' => $userId,
                    'payment_type' => (string) $p->payment_type,
                    'fee_category' => $category,
                    'amount' => (float) $p->amount,
                    'reference' => (string) $p->reference,
                    'status' => (string) $p->status,
                    'mode' => $p->mode ?? null,
                    'academic_session' => $p->academic_session ?? null,
                    'academic_semester' => $p->academic_semester ?? null,
                    'import_status' => $status,
                    'legacy_created_at' => $p->created_at,
                    'legacy_updated_at' => $p->updated_at,
                    'legacy_deleted_at' => $p->deleted_at ?? null,
                ]);
            }
            $this->ctx->count('credo_archive', 'created');
        }, null, 'Archive Credo payments');
    }

    /** The second Credo flow: enrollments (paying_for, payment_status 1 = verified). */
    private function archiveEnrollments(): void
    {
        if (! $this->legacyHas($this->ctx, 'enrollments')) {
            return;
        }
        $types = config('legacy_migration.payment_types');

        $this->eachLegacy($this->ctx, 'enrollments', function ($e) use ($types) {
            if (! $this->ctx->isDryRun() && DB::table('legacy_credo_payments')->where('source_table', 'enrollments')->where('legacy_id', $e->id)->exists()) {
                $this->ctx->skip('credo_archive', 'Already archived in an earlier run (enrollments table).');

                return;
            }
            $category = $types[Str::lower(trim((string) $e->paying_for))] ?? null;
            $status = match (true) {
                $category === null => 'UNKNOWN_TYPE',
                ! self::enrolmentPaid($e) => 'NOT_PAID',
                default => 'ARCHIVED',
            };
            if (! $this->ctx->isDryRun()) {
                $this->ctx->insert('legacy_credo_payments', [
                    'source_table' => 'enrollments',
                    'legacy_id' => $e->id,
                    'legacy_reg_number' => $e->reg_number,
                    'legacy_email' => $e->email,
                    'payment_type' => (string) $e->paying_for,
                    'fee_category' => $category,
                    'amount' => (float) $e->amount,
                    'reference' => (string) $e->reference,
                    'status' => self::enrolmentPaid($e) ? 'paid' : 'pending (payment_status=' . ($e->payment_status ?? 'null') . ')',
                    'academic_session' => $e->academic_session,
                    'import_status' => $status,
                    'legacy_created_at' => $e->created_at,
                    'legacy_updated_at' => $e->updated_at,
                ]);
            }
            $this->ctx->count('credo_archive', 'created');
        }, null, 'Archive Credo payments (enrollments)');
    }

    public static function enrolmentPaid(object $e): bool
    {
        return in_array(Str::lower(trim((string) ($e->payment_status ?? ''))), ['1', 'true', 'paid', 'success', 'successful'], true);
    }

    /** Paid enrollments receipts, grouped by the migrated person they belong to. */
    private function indexEnrollments(): void
    {
        if (! $this->legacyHas($this->ctx, 'enrollments')) {
            return;
        }
        $types = config('legacy_migration.payment_types');
        $this->ctx->legacy->table('enrollments')->orderBy('id')->each(function ($e) use ($types) {
            $e->category = $types[Str::lower(trim((string) $e->paying_for))] ?? null;
            if ($e->category === null || ! self::enrolmentPaid($e)) {
                return;
            }
            $userId = $this->userForEnrolment($e);
            if ($userId === null) {
                $this->ctx->warning('ENROLMENT_PAYMENT_NO_PERSON', 'payment', 'enrollments', $e->id, "Paid Credo payment {$e->reference} (₦" . number_format((float) $e->amount) . ", {$e->paying_for}) matches no migrated person by reg number \"{$e->reg_number}\" or email \"{$e->email}\". It stays in the Credo archive.");

                return;
            }
            $e->source = 'enrollments';
            $e->academic_session = $e->academic_session ?? null;
            $this->enrolmentReceipts[$userId] = ($this->enrolmentReceipts[$userId] ?? collect())->push($e);
        });
    }

    private function userForEnrolment(object $e): ?int
    {
        $reg = trim((string) $e->reg_number);
        if ($reg !== '') {
            $id = DB::table('students')->whereRaw('LOWER(matric_number) = ?', [Str::lower($reg)])->value('user_id')
                ?? DB::table('users')->where('username', Str::lower($reg))->value('id');
            if ($id !== null) {
                return (int) $id;
            }
        }
        $email = LegacyValues::email($e->email);

        return $email !== null ? $this->intOrNull(DB::table('users')->where('email', $email)->value('id')) : null;
    }

    private function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    /** Add a person's enrollments receipts, skipping references already counted from payment_logs. */
    private function withEnrolments(int $userId, Collection $receipts): Collection
    {
        $extra = $this->enrolmentReceipts[$userId] ?? collect();
        unset($this->enrolmentReceipts[$userId]);
        $seen = $receipts->mapWithKeys(fn ($p) => [Str::lower(trim((string) $p->reference)) => true])->all();
        foreach ($extra as $e) {
            $ref = Str::lower(trim((string) $e->reference));
            if ($ref !== '' && isset($seen[$ref])) {
                $this->setArchive($e->id, ['import_status' => 'DUPLICATE', 'user_id' => $userId > 0 ? $userId : null], 'enrollments');
                $this->ctx->skip('payment', 'The same Credo reference is in payment_logs and enrollments; counted once.');

                continue;
            }
            $seen[$ref] = true;
            $receipts->push($e);
        }

        return $receipts;
    }

    private function finishArchive(): void
    {
        if ($this->ctx->isDryRun()) {
            return;
        }
        $n = DB::table('legacy_credo_payments')->where('import_status', 'ARCHIVED')->whereNull('payment_id')
            ->update(['import_status' => 'NO_PERSON']);
        if ($n > 0) {
            $this->ctx->warning('PAYMENTS_WITHOUT_PERSON', 'payment', 'payment_logs', null, "$n paid Credo payment(s) belong to nobody who was migrated (deleted or unmatched people). They stay in the Credo archive; see Payments > not imported.", ['rows' => $n]);
        }
    }

    // ----------------------------------------------------------------- credit

    private function creditPeople(): void
    {
        $this->eachLegacy($this->ctx, 'application_payments', function ($a) {
            $userId = $this->lookups->userId('application_payments', $a->id);
            if ($userId === null) {
                return;
            }
            $this->ctx->atomic('payment', 'application_payments', $a->id, fn () => $this->creditPerson('application_payments', $a, $userId, $this->withEnrolments($userId, $this->receipts($a->id))));
        }, fn ($q) => $q->whereNull('deleted_at'), 'Credit people (application_payments)');

        // users-table students: no Credo receipts of their own (payments were
        // always logged against application_payments), only status flags.
        $this->eachLegacy($this->ctx, 'users', function ($u) {
            $userId = $this->lookups->userId('users', $u->id);
            if ($userId === null) {
                return;
            }
            // Also an application_payments person: that row brought the
            // receipts and tuition. Only the one-off fees (application,
            // acceptance) are taken from this row too, when that row did not
            // already credit them (same invoice key, so never twice).
            $oneOffOnly = $this->isAlsoApplicationPaymentsPerson($userId);
            $this->ctx->atomic('payment', 'users', $u->id, fn () => $this->creditPerson('users', $u, $userId, $oneOffOnly ? collect() : $this->withEnrolments($userId, collect()), $oneOffOnly));
        }, fn ($q) => $q->whereNull('deleted_at')->where('role', 'STUDENT'), 'Credit people (users)');
    }

    private function isAlsoApplicationPaymentsPerson(int $userId): bool
    {
        return DB::table('legacy_id_map')->where('entity', 'user')->where('legacy_table', 'application_payments')->where('new_id', $userId)->exists();
    }

    /** Paid, typed receipts of one application_payments person, de-duplicated by Credo reference. */
    private function receipts(int|string $applicationPaymentsId): Collection
    {
        $types = config('legacy_migration.payment_types');
        $paid = config('legacy_migration.paid_statuses');
        $seen = [];

        return $this->ctx->legacy->table('payment_logs')->where('user_id', $applicationPaymentsId)->orderBy('id')->get()
            ->filter(function ($p) use ($types, $paid, &$seen) {
                $p->category = $types[Str::lower(trim((string) $p->payment_type))] ?? null;
                if ($p->category === null || ! in_array(Str::lower(trim((string) $p->status)), $paid, true)) {
                    return false;
                }
                $ref = Str::lower(trim((string) $p->reference));
                if ($ref !== '' && isset($seen[$ref])) {
                    // Counted in the summary, not one issue per repeat (2026-11-19).
                    $this->ctx->skip('payment', 'The old portal logged the same Credo reference more than once; counted once.');
                    $this->setArchive($p->id, ['import_status' => 'DUPLICATE'], 'payment_logs');

                    return false;
                }
                $seen[$ref] = $p->id;

                return true;
            })->values();
    }

    private function creditPerson(string $table, object $row, int $userId, Collection $receipts, bool $oneOffOnly = false): void
    {
        $studentId = $this->lookups->studentId($table, $row->id);
        $personSession = LegacyValues::session($row->current_academic_session ?? null)
            ?? LegacyValues::session($row->academic_session ?? null)
            ?? $this->currentSession;

        // One-off fees: a Credo receipt means it was paid in full at the old
        // price - never ask for a "balance" because today's fee is higher.
        foreach (['APPLICATION' => 'application_payment_status', 'ACCEPTANCE' => 'acceptance_fee_payment_status'] as $category => $flagColumn) {
            $mine = $receipts->where('category', $category);
            $this->credit($table, $row, $userId, $studentId, $category, null, true, $mine,
                $mine->isNotEmpty() ? 'FULLY_PAID' : $this->flag($row->{$flagColumn} ?? null), 0.0);
        }

        if ($oneOffOnly) {
            return;
        }

        // Tuition, per session. The flag/amount on the old row describe the
        // person's own current session.
        $bySession = $receipts->where('category', 'TUITION')->groupBy(fn ($p) => LegacyValues::session($p->academic_session ?? null)
            ?? Lookups::sessionForDate($p->created_at) ?? $personSession);
        $sessions = $bySession->keys()->push($personSession)->unique()->filter();

        foreach ($sessions as $session) {
            $isPersonCurrent = $session === $personSession;
            // The person's own session: trust the old flags. The portal's
            // current session (if it is not theirs): receipts only, balance
            // at today's fee. Any earlier session: history, settled.
            $flag = match (true) {
                $isPersonCurrent => $this->flag($row->tuition_payment_status ?? null),
                $session === $this->currentSession => null,
                default => 'FULLY_PAID_IF_RECEIPTS',
            };
            $this->credit($table, $row, $userId, $studentId, 'TUITION', $session, $session === $this->currentSession,
                $bySession->get($session, collect()), $flag,
                $isPersonCurrent ? (float) ($row->tuition_amount_paid ?? 0) : 0.0);
        }
    }

    private function flag(?string $v): ?string
    {
        $v = Str::upper(trim((string) $v));

        return match ($v) {
            'FULLY_PAID', 'PAID', '1', 'TRUE' => 'FULLY_PAID',
            'PART_PAID', 'PARTIAL', 'PARTIALLY_PAID' => 'PART_PAID',
            '', 'NULL' => null,
            default => 'UNPAID',
        };
    }

    /**
     * An invoice put on a placeholder fee type (nothing was set up when it was
     * imported) moves onto the real fee type once Fee Management has one, so
     * the app recognises the fee as paid.
     */
    private function relinkPlaceholder(string $table, object $row, int $invoiceId, string $category, ?string $session, bool $isCurrentSession): void
    {
        if ($this->ctx->isDryRun() || $invoiceId <= 0) {
            return;
        }
        $invoice = DB::table('invoices')->where('id', $invoiceId)->first(['id', 'user_id', 'fee_type_id']);
        if ($invoice === null || DB::table('fee_types')->where('id', $invoice->fee_type_id)->value('description') !== FeeTypes::PLACEHOLDER) {
            return;
        }
        $sessionId = $session !== null ? $this->lookups->sessionId($session) : null;
        $real = $this->feeTypes->resolve($category, $sessionId, $isCurrentSession, false);
        if ($real === null) {
            return;
        }
        $other = DB::table('invoices')->where('user_id', $invoice->user_id)->where('fee_type_id', $real->id)->where('session_id', $real->session_id ?? null)->first(['id', 'amount_paid', 'status']);
        if ($other !== null) {
            // The person opened the same fee in the new portal before the
            // import (2026-11-18). Nothing paid there: that unpaid invoice is
            // removed (its unfinished checkout attempts move to the paid one)
            // and the paid one takes its place. Paid there too: paid twice.
            $paidThere = DB::table('payments')->where('invoice_id', $other->id)->where('status', 'COMPLETED')->sum('amount');
            if ($paidThere > 0 || (float) $other->amount_paid > 0) {
                $this->ctx->error('PAID_TWICE', 'invoice', $table, $row->id, "Paid {$real->name} on the old portal AND again in this portal (invoice #{$other->id}, ₦" . number_format((float) max($paidThere, $other->amount_paid)) . "). Bursary: refund one of them; the old-portal invoice #$invoiceId stays on its placeholder fee.", ['invoiceId' => $invoiceId, 'newInvoiceId' => (int) $other->id]);

                return;
            }
            $this->ctx->info('UNPAID_INVOICE_REPLACED', 'invoice', $table, $row->id, "Unpaid {$real->name} invoice #{$other->id} from this portal was replaced by the old-portal paid invoice #$invoiceId, so this person is not asked to pay again.");
            if (! $this->ctx->isDryRun()) {
                DB::table('payments')->where('invoice_id', $other->id)->update(['invoice_id' => $invoiceId]);
                DB::table('invoices')->where('id', $other->id)->delete();
            }
        }
        $this->ctx->update('invoices', $invoiceId, ['fee_type_id' => $real->id, 'session_id' => $real->session_id ?? null]);
        $this->ctx->count('invoice', 'updated');
    }

    /**
     * @param  string|null  $flag  FULLY_PAID | PART_PAID | UNPAID | null |
     *                             FULLY_PAID_IF_RECEIPTS (a past session: its receipts are history, settled)
     */
    private function credit(string $table, object $row, int $userId, ?int $studentId, string $category, ?string $session, bool $isCurrentSession, Collection $receipts, ?string $flag, float $claimed): void
    {
        $ctx = $this->ctx;
        $paid = round((float) $receipts->sum('amount'), 2);
        if ($flag === 'FULLY_PAID_IF_RECEIPTS') {
            $flag = $paid > 0 ? 'FULLY_PAID' : null;
        }
        if ($paid <= 0 && ! in_array($flag, self::PAID_FLAGS, true) && $claimed <= 0) {
            return;   // never paid anything for this fee
        }

        $invoiceKey = "$userId:$category:" . ($session ?? '-');
        if (($existingInvoiceId = $ctx->mapGet('invoice_key', $invoiceKey, 'invoice')) !== null) {
            $this->relinkPlaceholder($table, $row, $existingInvoiceId, $category, $session, $category !== 'TUITION' || $isCurrentSession);
            $ctx->skip('invoice', 'An invoice for this student, fee and session was already created.');

            return;
        }

        $sessionId = $session !== null ? $this->lookups->sessionId($session) : null;
        $feeType = $this->feeTypes->resolve($category, $sessionId, $category !== 'TUITION' || $isCurrentSession);
        if ($feeType === null) {
            $ctx->error('NO_FEE_TYPE', 'invoice', $table, $row->id, "No $category fee type" . ($session ? " for $session" : '') . ' to credit this payment to.');
            foreach ($receipts as $p) {
                $this->setArchive($p->id, ['import_status' => 'NO_FEE_TYPE', 'user_id' => $userId > 0 ? $userId : null], $p->source ?? 'payment_logs');
            }

            return;
        }

        $credit = max($paid, $claimed);
        $feeAmount = (float) $feeType->amount;
        // Marked fully paid with no receipt and no price to go by (the fee
        // type is a ₦0 placeholder): still recorded as a PAID invoice, amount
        // unknown, so the person is never asked to pay again. Before
        // 2026-11-17 this returned silently and Check results reported
        // PAID_FEE_NOT_CREDITED.
        $amountUnknown = false;
        if ($flag === 'FULLY_PAID') {
            if ($credit <= 0) {
                $credit = $feeAmount;
            }
            $amountUnknown = $credit <= 0;
            $amount = $credit;
        } elseif ($feeAmount > 0 && ($category !== 'TUITION' || $isCurrentSession)) {
            $amount = $feeAmount;
            if ($credit > 0 && $credit < $amount) {
                $ctx->info('BALANCE_AT_CURRENT_PRICE', 'invoice', $table, $row->id, "$category was part-paid (₦" . number_format($credit) . "). The balance uses today's fee of ₦" . number_format($amount) . '; adjust the invoice in Fee Management if the old price was different.', ['paid' => $credit, 'fee' => $amount]);
            }
        } else {
            $amount = $credit;
        }
        if ($credit <= 0 && ! $amountUnknown) {
            return;
        }
        if ($amountUnknown) {
            $ctx->info('PAID_AMOUNT_UNKNOWN', 'invoice', $table, $row->id, "The old portal marks $category as fully paid, with no Credo receipt and no price set here yet. Recorded as a PAID invoice (amount unknown) so they are not charged again.", ['category' => $category]);
        }
        if ($paid > 0 && $flag === 'UNPAID') {
            $ctx->warning('RECEIPT_BUT_UNPAID_FLAG', 'invoice', $table, $row->id, "Credo receipts of ₦" . number_format($paid) . " exist for $category, but the old portal says UNPAID. The receipts were credited.");
        }
        // One warning per person and fee: PAID_TOTAL_MISMATCH already says
        // what was credited, so STATUS_WITHOUT_RECEIPT is not raised as well.
        $mismatchReported = $claimed > 0 && abs($claimed - $paid) > 0.5;
        if ($mismatchReported) {
            $ctx->warning('PAID_TOTAL_MISMATCH', 'invoice', $table, $row->id, "The old portal says ₦" . number_format($claimed) . " tuition was paid, but Credo receipts add up to ₦" . number_format($paid) . '. ₦' . number_format($credit) . ' was credited' . ($credit - $paid > 0.005 ? ' (₦' . number_format($credit - $paid) . ' as a LEGACY adjustment payment, so they are not charged again; Bursary should confirm)' : '') . '.', ['legacyAmount' => $claimed, 'receiptsAmount' => $paid, 'credited' => $credit]);
        }

        $invoiceSessionId = $feeType->session_id ?? null;
        if ($userId > 0 && DB::table('invoices')->where('user_id', $userId)->where('fee_type_id', $feeType->id)->where('session_id', $invoiceSessionId)->exists()) {
            $ctx->error('INVOICE_EXISTS', 'invoice', $table, $row->id, "This person already has a {$feeType->name} invoice that the migration did not create. Reconcile it by hand in Fee Management.");

            return;
        }

        $status = $credit + 0.005 >= $amount ? 'PAID' : 'PARTIALLY_PAID';
        $firstDate = $receipts->min('created_at');
        $invoiceId = $ctx->insert('invoices', [
            'user_id' => $userId,
            'student_id' => $studentId,
            'session_id' => $invoiceSessionId,
            'invoice_number' => substr(sprintf('LEG-%d-%s-%s', $userId, substr($category, 0, 3), $sessionId ?? 0), 0, 30),
            'fee_type_id' => $feeType->id,
            'amount' => $amount,
            'amount_paid' => $credit,
            'due_date' => LegacyValues::date($firstDate) ?? now(),
            'status' => $status,
            'issued_by' => $this->lookups->actorId(),
        ]);
        $ctx->mapPut('invoice_key', $invoiceKey, 'invoice', 'invoices', $invoiceId);
        $ctx->count('invoice', 'created');

        foreach ($receipts as $p) {
            $reference = trim((string) $p->reference);
            if ($reference === '' || strlen($reference) > 50 || DB::table('payments')->where('reference_number', $reference)->exists()) {
                $reference = 'LEGACY-CREDO-' . (($p->source ?? 'payment_logs') === 'enrollments' ? 'E' : '') . $p->id;
            }
            $paymentId = $ctx->insert('payments', [
                'invoice_id' => $invoiceId,
                'amount' => (float) $p->amount,
                'method' => 'GATEWAY',
                'gateway' => 'credo', // the resolver's provider name (was 'CREDO': "Unknown payment gateway")
                'reference_number' => $reference,
                'gateway_transaction_id' => mb_substr((string) $p->reference, 0, 100),
                'status' => 'COMPLETED',
                'paid_at' => LegacyValues::date($p->created_at) ?? now(),
                'verified_at' => now(),
                'verified_via' => 'LEGACY_IMPORT',
            ]);
            $source = $p->source ?? 'payment_logs';
            $ctx->mapPut($source, $p->id, 'payment', 'payments', $paymentId);
            $this->setArchive($p->id, ['import_status' => 'IMPORTED', 'invoice_id' => $invoiceId, 'payment_id' => $paymentId, 'user_id' => $userId] + ($source === 'payment_logs' ? ['legacy_person_table' => 'application_payments'] : []), $source);
            $ctx->count('payment', 'created');
        }

        if ($credit - $paid > 0.005) {
            $ctx->insert('payments', [
                'invoice_id' => $invoiceId,
                'amount' => round($credit - $paid, 2),
                'method' => 'BANK_TRANSFER',
                'gateway' => 'LEGACY',
                'reference_number' => substr('LEGACY-ADJ-' . $invoiceId . '-' . $table[0] . $row->id, 0, 50),
                'status' => 'COMPLETED',
                'paid_at' => now(),
                'verified_at' => now(),
                'verified_via' => 'LEGACY_IMPORT',
            ]);
            $ctx->count('payment', 'created');
            if (! $mismatchReported) {
                $ctx->warning('STATUS_WITHOUT_RECEIPT', 'payment', $table, $row->id, "The old portal marks $category as paid (₦" . number_format($credit - $paid) . ' more than the Credo receipts show). A LEGACY adjustment payment was recorded so they are not charged again. Bursary should confirm.', ['adjustment' => round($credit - $paid, 2), 'category' => $category]);
            }
        }
    }

    private function setArchive(int|string $legacyId, array $values, string $source): void
    {
        if (! $this->ctx->isDryRun()) {
            DB::table('legacy_credo_payments')->where('source_table', $source)->where('legacy_id', $legacyId)->update($values);
        }
    }
}
