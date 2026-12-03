<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\Payment;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Credo export audit (2026-11-25). Credo's transactions export (the CSV its
 * dashboard downloads) is uploaded on Payment Checks and matched against the
 * portal's payments, so the two stay in sync:
 *
 * - CONFIRMED: a successful Credo payment the portal has (same reference),
 *   same amount, same person, paid.
 * - MISSING: a successful Credo payment that matches a portal user (email,
 *   then phone, then name) but isn't in the portal: Add it (on an invoice of
 *   theirs, dated as Credo dated it) or Skip it.
 * - NOT_ON_CREDO: a completed online payment on the portal, paid inside the
 *   export's dates, that the export doesn't have: Keep it or Delete it.
 * - OTHER: everything else, with why (not paid on Credo, no or several
 *   matching users, amount / person / status differs, a repeated line).
 *
 * Uploading changes nothing. Every change is audited; decisions are kept
 * across uploads.
 */
class CredoExportAuditService
{
    /** Export columns this needs, as Credo names them (case and spacing ignored). */
    private const COLUMNS = [
        'date' => 'date', 'payment reference' => 'paymentRef', 'transaction reference' => 'transRef', 'crn' => 'crn',
        'debited amount' => 'debited', 'fee amount' => 'fee', 'settled amount' => 'settled', 'status' => 'status',
        'customer name' => 'name', 'customer email' => 'email', 'service code' => 'serviceCode', 'service name' => 'serviceName',
        'customer phone' => 'phone', 'payment method' => 'method', 'attempt count' => 'attempts',
    ];

    /** @var array<string, mixed> lookups for one plan */
    private array $ctx = [];

    public function __construct(private readonly AuditService $audit) {}

    // ------------------------------------------------------------- upload

    public function upload(UploadedFile $file, User $actor): array
    {
        $rows = $this->parse((string) file_get_contents($file->getRealPath()));
        abort_if($rows === [], Response::HTTP_UNPROCESSABLE_ENTITY, 'The file has no transactions.');

        DB::table('credo_export_uploads')->insert([
            'file_name' => mb_substr($file->getClientOriginalName() ?: 'credo-export.csv', 0, 255),
            'row_count' => count($rows),
            'rows' => json_encode($rows),
            'uploaded_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'CredoExportUpload', 'entityId' => null,
            'newValues' => ['file' => $file->getClientOriginalName(), 'rows' => count($rows)]]);

        return $this->current();
    }

    /** @return list<array<string, mixed>> */
    public function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream);
        abort_if(! is_array($header), Response::HTTP_UNPROCESSABLE_ENTITY, 'The file is empty.');
        $index = [];
        foreach ($header as $i => $name) {
            $key = Str::of((string) $name)->lower()->squish()->toString();
            if (isset(self::COLUMNS[$key])) {
                $index[self::COLUMNS[$key]] = $i;
            }
        }
        foreach (['transRef', 'paymentRef', 'status', 'date'] as $needed) {
            abort_if(! isset($index[$needed]), Response::HTTP_UNPROCESSABLE_ENTITY,
                'This is not a Credo transactions export: it needs the columns DATE, PAYMENT REFERENCE, TRANSACTION REFERENCE and STATUS.');
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream)) !== false) {
            $line++;
            if ($cells === [null] || trim(implode('', $cells)) === '') {
                continue;
            }
            $get = fn (string $k) => isset($index[$k]) ? trim((string) ($cells[$index[$k]] ?? '')) : '';
            $rows[] = [
                'line' => $line,
                'date' => $this->date($get('date')),
                'paymentRef' => $get('paymentRef'),
                'transRef' => $get('transRef'),
                'crn' => $get('crn'),
                'debited' => $this->money($get('debited')),
                'fee' => $this->money($get('fee')),
                'settled' => $this->money($get('settled')),
                'status' => $get('status'),
                'name' => Str::squish($get('name')),
                'email' => Str::lower($get('email')),
                'serviceCode' => $get('serviceCode'),
                'phone' => $get('phone'),
                'method' => $get('method'),
            ];
        }
        fclose($stream);

        return $rows;
    }

    // ------------------------------------------------------------- plan

    public function current(): ?array
    {
        $upload = DB::table('credo_export_uploads')->orderByDesc('id')->first();
        if ($upload === null) {
            return null;
        }

        return [
            'upload' => [
                'id' => (int) $upload->id,
                'fileName' => $upload->file_name,
                'rows' => (int) $upload->row_count,
                'uploadedAt' => Carbon::parse($upload->created_at)->toIso8601String(),
                'uploadedBy' => $this->userName($upload->uploaded_by),
            ],
            'plan' => $this->plan(json_decode((string) $upload->rows, true) ?: []),
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    public function plan(array $rows): array
    {
        $this->prepare($rows);
        $confirmed = $missing = $other = [];
        $matchedPaymentIds = [];
        $seen = [];

        foreach ($rows as $row) {
            $key = Str::lower($row['transRef'] !== '' ? $row['transRef'] : $row['paymentRef']);
            if ($key === '') {
                $other[] = $this->otherRow($row, 'NO_REFERENCE', 'The row has no payment or transaction reference.');

                continue;
            }
            if (isset($seen[$key])) {
                $other[] = $this->otherRow($row, 'REPEATED_LINE', 'The same transaction appears more than once in the file; only the first line counts.');

                continue;
            }
            $seen[$key] = true;

            $payment = $this->paymentFor($row);
            if ($payment !== null) {
                $matchedPaymentIds[(int) $payment->id] = true;
            }

            if (Str::lower($row['status']) !== 'successful') {
                $other[] = $this->otherRow($row, 'NOT_PAID', "Credo shows \"{$row['status']}\": the payer started but didn't finish, so nothing was paid."
                    .($payment !== null && $payment->status === 'COMPLETED' ? " But the portal has it as paid (payment #{$payment->id}): check it." : ''), $payment);

                continue;
            }

            $people = $this->peopleFor($row);
            if ($payment !== null) {
                $item = $this->baseRow($row, (int) $payment->user_id) + ['payment' => $this->paymentSummary($payment), 'person' => $this->person((int) $payment->user_id, $people['by'] ?? 'the portal payment')];
                $amountOk = $this->same((float) $payment->amount, $row['settled']) || $this->same((float) $payment->amount, $row['debited']);
                $samePerson = $people['ids'] === [] || in_array((int) $payment->user_id, $people['ids'], true);
                if (! $amountOk) {
                    $other[] = $item + ['reason' => 'AMOUNT_DIFFERS', 'explanation' => 'Credo settled ₦'.number_format($row['settled'], 2).' (₦'.number_format($row['debited'], 2).' debited) but the portal payment is ₦'.number_format((float) $payment->amount, 2).'.'];
                } elseif (! $samePerson) {
                    $other[] = $item + ['reason' => 'PERSON_DIFFERS', 'explanation' => "Credo's customer ({$row['name']}, {$row['email']}) is not the person the portal payment is for (".($this->userName((int) $payment->user_id) ?? 'unknown').').'];
                } elseif ($payment->status !== 'COMPLETED') {
                    $other[] = $item + ['reason' => 'STATUS_DIFFERS', 'explanation' => "Credo says Successful but the portal payment is {$payment->status}. Check it under Payment checks (Check with Credo)."];
                } else {
                    $confirmed[] = $item;
                }

                continue;
            }

            if (count($people['ids']) > 1) {
                $other[] = $this->otherRow($row, 'SEVERAL_PEOPLE', 'More than one portal user matches ('.implode(', ', array_map(fn ($id) => $this->userName($id) ?? "#$id", $people['ids'])).") by {$people['by']}: add it by hand on the right invoice.");

                continue;
            }
            if ($people['ids'] === []) {
                $other[] = $this->otherRow($row, 'NO_PERSON', 'No portal user has this email, phone number or name'
                    .($people['badPhone'] ? ' (the phone number in the export is spoilt: "'.$row['phone'].'")' : '').'. Nothing can be recorded until they have an account.');

                continue;
            }

            $userId = $people['ids'][0];
            $decision = $this->ctx['decisions']['CREDO_ROW'][$key] ?? null;
            $missing[] = $this->baseRow($row, $userId) + [
                'person' => $this->person($userId, $people['by']),
                'invoices' => $invoices = $this->invoicesFor($userId, $row['settled']),
                'feeTypes' => $this->feeTypesFor($userId, $row['settled'], $invoices),
                'decision' => $decision !== null ? ['action' => $decision->action, 'by' => $this->userName($decision->decided_by), 'at' => Carbon::parse($decision->updated_at)->toIso8601String(), 'paymentId' => $decision->payment_id] : null,
            ];
        }

        [$notOnCredo, $outside, $legacy] = $this->portalOnly($rows, $matchedPaymentIds);

        $info = [];
        if ($legacy > 0) {
            $info[] = "$legacy old-portal credit(s) with no Credo receipt (\"LEGACY\") are not compared here: use \"Check all with Credo\" and the old payment log above.";
        }
        if ($outside > 0) {
            $info[] = "$outside completed online payment(s) on the portal fall outside this export's dates and were not compared.";
        }

        return [
            'period' => $this->ctx['period'],
            'summary' => [
                'rows' => count($rows),
                'confirmed' => count($confirmed),
                'missing' => count(array_filter($missing, fn ($m) => $m['decision'] === null)),
                'missingDecided' => count(array_filter($missing, fn ($m) => $m['decision'] !== null)),
                'notOnCredo' => count(array_filter($notOnCredo, fn ($p) => $p['decision'] === null)),
                'notOnCredoKept' => count(array_filter($notOnCredo, fn ($p) => $p['decision'] !== null)),
                'other' => count($other),
            ],
            'confirmed' => $confirmed,
            'missing' => $missing,
            'notOnCredo' => $notOnCredo,
            'other' => $other,
            'info' => $info,
        ];
    }

    // ------------------------------------------------------------- decisions

    /**
     * Record Credo payments missing on the portal (each on the invoice the
     * admin chose, dated as Credo dated it). Only rows still MISSING.
     * Given a fee type instead of an invoice (2026-11-26), the person's open
     * invoice for it is used, else one is made. A sessionId is the session
     * the admin chose, kept as set by an admin.
     *
     * @param  list<array{transRef: string, invoiceId?: int|null, feeTypeId?: int|null, sessionId?: int|null}>  $items
     * @return array{added: int, errors: list<string>}
     */
    public function add(array $items, User $actor): array
    {
        $plan = $this->latestPlan();
        $byRef = collect($plan['missing'])->keyBy(fn ($m) => Str::lower($m['transRef'] ?: $m['paymentRef']));
        $added = 0;
        $errors = [];

        foreach ($items as $it) {
            $key = Str::lower(trim((string) $it['transRef']));
            $m = $byRef->get($key);
            if ($m === null || ($m['decision']['action'] ?? null) === 'ADDED') {
                $errors[] = "{$it['transRef']}: not a missing payment any more.";

                continue;
            }
            $feeTypeId = (int) ($it['feeTypeId'] ?? 0);
            $invoice = null;
            if ($feeTypeId > 0) {
                if (! collect($m['feeTypes'] ?? [])->contains('id', $feeTypeId)) {
                    $errors[] = "{$it['transRef']}: that fee type can't be used for {$m['person']['name']}.";

                    continue;
                }
            } else {
                $invoice = DB::table('invoices')->where('id', (int) ($it['invoiceId'] ?? 0))->first(['id', 'user_id', 'invoice_number']);
                if ($invoice === null || (int) $invoice->user_id !== (int) $m['person']['id']) {
                    $errors[] = "{$it['transRef']}: invoice #".($it['invoiceId'] ?? '?')." is not {$m['person']['name']}'s.";

                    continue;
                }
            }
            if (Payment::query()->whereIn('reference_number', array_filter([$m['paymentRef'], $m['transRef']]))->exists()) {
                $errors[] = "{$it['transRef']}: a payment with this reference already exists.";

                continue;
            }

            $sessionId = (int) ($it['sessionId'] ?? 0) ?: null;
            DB::transaction(function () use ($m, $invoice, $feeTypeId, $sessionId, $actor, $key, &$added) {
                $payment = $this->recordReceipt($m, (int) $m['person']['id'], $invoice, $feeTypeId, $sessionId, $actor, 'CREDO_EXPORT');
                DB::table('credo_export_decisions')->updateOrInsert(['kind' => 'CREDO_ROW', 'item_key' => $key],
                    ['action' => 'ADDED', 'payment_id' => $payment->id, 'decided_by' => $actor->id, 'updated_at' => now(), 'created_at' => now()]);
                $added++;
            });
        }

        return ['added' => $added, 'errors' => $errors];
    }

    /**
     * Record a Credo receipt as a completed, Credo-confirmed payment for the
     * person: on $invoice, or on their open invoice for $feeTypeId (made if
     * none). Shared by the export's Add and by assigning an unassigned
     * payment (2026-12-03). Call inside a transaction.
     *
     * @param  array{settled: float|int|string, method: ?string, paymentRef: ?string, transRef: ?string, serviceCode: ?string, date: ?string}  $m
     */
    public function recordReceipt(array $m, int $userId, ?object $invoice, int $feeTypeId, ?int $sessionId, User $actor, string $source, ?string $extra = null): Payment
    {
        $who = trim("{$actor->first_name} {$actor->last_name}") ?: $actor->email;
        $invoice ??= $this->invoiceForFeeType($userId, $feeTypeId, (float) $m['settled'], $m['date'], $actor);
        // An old-portal invoice whose amount was never recorded (₦0): this receipt is its amount.
        DB::table('invoices')->where('id', $invoice->id)->where('amount', '<=', 0)->update(['amount' => $m['settled'], 'updated_at' => now()]);
        $payment = Payment::query()->create([
            'invoice_id' => $invoice->id,
            'amount' => $m['settled'],
            'method' => match (Str::lower((string) $m['method'])) {
                'card' => 'CARD', 'bank transfer' => 'BANK_TRANSFER', 'ussd' => 'USSD', default => 'GATEWAY',
            },
            'gateway' => 'credo',
            'reference_number' => mb_substr($m['paymentRef'] ?: $m['transRef'], 0, 50),
            'gateway_transaction_id' => $m['transRef'] ?: null,
            'gateway_service_code' => $m['serviceCode'] ?: null,
            'status' => 'COMPLETED',
            'paid_at' => $m['date'] ? Carbon::parse($m['date']) : now(),
        ] + ($sessionId !== null ? ['session_id' => $sessionId, 'session_source' => 'ADMIN'] : []) + [
            'verified_at' => now(),
            'verified_via' => 'CREDO_EXPORT',
            'is_test_mode' => false,
            'gateway_check_status' => 'CONFIRMED',
            'gateway_check_message' => mb_substr("In Credo's export (".($m['date'] ? Carbon::parse($m['date'])->format('j M Y') : 'no date')."); added by $who on ".now()->format('j M Y').'.'.($extra ? " $extra" : ''), 0, 500),
            'gateway_checked_at' => now(),
        ]);
        PaymentCheckService::recompute((int) $invoice->id);
        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'Payment', 'entityId' => $payment->id,
            'newValues' => ['source' => $source, 'transRef' => $m['transRef'], 'paymentRef' => $m['paymentRef'], 'amount' => $m['settled'], 'invoiceId' => $invoice->id, 'paidAt' => $m['date']]]);

        return $payment;
    }

    /** The current export's successful payments no portal user matches (2026-12-03). @return list<array<string, mixed>> */
    public function noPersonRows(): array
    {
        return array_values(array_filter($this->latestPlan()['other'], fn ($o) => ($o['reason'] ?? null) === 'NO_PERSON'));
    }

    /**
     * The person's invoices and the fee types a receipt of $amount could go
     * on, the likeliest first (2026-12-03).
     *
     * @return array{invoices: list<array<string, mixed>>, feeTypes: list<array<string, mixed>>}
     */
    public function optionsFor(int $userId, float $amount): array
    {
        $invoices = $this->invoicesFor($userId, $amount);

        return ['invoices' => $invoices, 'feeTypes' => $this->feeTypesFor($userId, $amount, $invoices)];
    }

    /** @param list<string> $transRefs */
    public function skip(array $transRefs, User $actor): int
    {
        return $this->decide('CREDO_ROW', array_map(fn ($r) => Str::lower(trim($r)), $transRefs), 'SKIP', $actor);
    }

    /** Clear a Skip or Keep, so the item is asked about again. @param list<string> $keys */
    public function reopen(string $kind, array $keys, User $actor): int
    {
        $keys = array_map(fn ($k) => Str::lower(trim((string) $k)), $keys);
        $n = DB::table('credo_export_decisions')->where('kind', $kind)->whereIn('item_key', $keys)->whereIn('action', ['SKIP', 'KEEP'])->delete();
        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'CredoExportDecision', 'entityId' => null, 'newValues' => ['kind' => $kind, 'keys' => $keys]]);

        return $n;
    }

    /** @param list<int> $paymentIds */
    public function keep(array $paymentIds, User $actor): int
    {
        return $this->decide('PORTAL_PAYMENT', array_map('strval', $paymentIds), 'KEEP', $actor);
    }

    /**
     * Delete portal payments the export doesn't have. Only ones currently on
     * the "Not on Credo" list; each invoice is recalculated.
     *
     * @param  list<int>  $paymentIds
     * @return array{deleted: int, errors: list<string>}
     */
    public function delete(array $paymentIds, User $actor): array
    {
        $allowed = collect($this->latestPlan()['notOnCredo'])->pluck('payment.id')->map(fn ($id) => (int) $id)->flip();
        $deleted = 0;
        $errors = [];
        foreach (array_unique($paymentIds) as $id) {
            if (! $allowed->has((int) $id)) {
                $errors[] = "Payment #$id is not on the \"Not on Credo\" list.";

                continue;
            }
            $p = Payment::query()->find($id);
            if ($p === null) {
                continue;
            }
            DB::transaction(function () use ($p, $actor, &$deleted) {
                $invoiceId = (int) $p->invoice_id;
                $old = $p->only(['reference_number', 'gateway_transaction_id', 'amount', 'status', 'paid_at', 'gateway', 'method']);
                $p->delete();
                PaymentCheckService::recompute($invoiceId);
                DB::table('credo_export_decisions')->where('kind', 'PORTAL_PAYMENT')->where('item_key', (string) $p->id)->delete();
                $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'Payment', 'entityId' => $p->id,
                    'oldValues' => $old + ['invoiceId' => $invoiceId], 'newValues' => ['source' => 'CREDO_EXPORT_NOT_ON_CREDO']]);
                $deleted++;
            });
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    // ------------------------------------------------------------- matching

    private function prepare(array $rows): void
    {
        $refs = collect($rows)->flatMap(fn ($r) => [$r['paymentRef'], $r['transRef']])->filter()->map(fn ($r) => Str::lower($r))->unique()->values()->all();
        $payments = $refs === [] ? collect() : Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where(fn ($q) => $q->whereIn(DB::raw('LOWER(payments.reference_number)'), $refs)->orWhereIn(DB::raw('LOWER(payments.gateway_transaction_id)'), $refs))
            ->get(['payments.*', 'invoices.user_id', 'invoices.invoice_number']);
        $byRef = [];
        foreach ($payments as $p) {
            foreach ([$p->reference_number, $p->gateway_transaction_id] as $r) {
                if ($r) {
                    $byRef[Str::lower($r)] ??= $p;
                }
            }
        }
        // Old-portal receipts imported into the portal, found through the archive.
        if ($refs !== [] && \Illuminate\Support\Facades\Schema::hasTable('legacy_credo_payments')) {
            $archived = DB::table('legacy_credo_payments')->whereIn(DB::raw('LOWER(reference)'), $refs)->whereNotNull('payment_id')->pluck('payment_id', 'reference');
            $extra = Payment::query()->join('invoices', 'invoices.id', '=', 'payments.invoice_id')->whereIn('payments.id', $archived->values())
                ->get(['payments.*', 'invoices.user_id', 'invoices.invoice_number'])->keyBy('id');
            foreach ($archived as $ref => $pid) {
                if (isset($extra[$pid])) {
                    $byRef[Str::lower($ref)] ??= $extra[$pid];
                }
            }
        }

        $users = DB::table('users')->whereNull('deleted_at')->get(['id', 'email', 'first_name', 'last_name', 'phone_number']);
        $byEmail = $byPhone = $names = [];
        foreach ($users as $u) {
            if ($u->email) {
                $byEmail[Str::lower(trim($u->email))][] = (int) $u->id;
            }
            if (($p = $this->phone((string) $u->phone_number)) !== null) {
                $byPhone[$p][] = (int) $u->id;
            }
            $first = Str::lower(trim((string) $u->first_name));
            $last = Str::lower(trim((string) $u->last_name));
            if ($first !== '' && $last !== '') {
                $names[] = [(int) $u->id, $first, $last];
            }
        }

        $dates = collect($rows)->pluck('date')->filter()->map(fn ($d) => Carbon::parse($d));
        $this->ctx = [
            'byRef' => $byRef,
            'byEmail' => $byEmail,
            'byPhone' => $byPhone,
            'names' => $names,
            'names_by_id' => $users->keyBy('id'),
            'decisions' => DB::table('credo_export_decisions')->get()->groupBy('kind')->map(fn ($g) => $g->keyBy('item_key'))->all(),
            'period' => $dates->isEmpty() ? null : ['from' => $dates->min()->toDateString(), 'to' => $dates->max()->toDateString()],
        ];
    }

    private function paymentFor(array $row): ?object
    {
        foreach ([$row['paymentRef'], $row['transRef']] as $r) {
            if ($r !== '' && isset($this->ctx['byRef'][Str::lower($r)])) {
                return $this->ctx['byRef'][Str::lower($r)];
            }
        }

        return null;
    }

    /** @return array{ids: list<int>, by: string|null, badPhone: bool} the portal users the Credo customer is: email first, then phone, then name */
    private function peopleFor(array $row): array
    {
        $badPhone = $row['phone'] !== '' && (stripos($row['phone'], 'e+') !== false);
        if ($row['email'] !== '' && isset($this->ctx['byEmail'][$row['email']])) {
            return ['ids' => array_values(array_unique($this->ctx['byEmail'][$row['email']])), 'by' => 'email', 'badPhone' => $badPhone];
        }
        $phone = $badPhone ? null : $this->phone($row['phone']);
        if ($phone !== null && isset($this->ctx['byPhone'][$phone])) {
            return ['ids' => array_values(array_unique($this->ctx['byPhone'][$phone])), 'by' => 'phone number', 'badPhone' => false];
        }
        $tokens = array_filter(explode(' ', Str::lower($row['name'])));
        if (count($tokens) >= 2) {
            $ids = [];
            foreach ($this->ctx['names'] as [$id, $first, $last]) {
                if (in_array($first, $tokens, true) && in_array($last, $tokens, true)) {
                    $ids[] = $id;
                }
            }
            if ($ids !== []) {
                return ['ids' => array_values(array_unique($ids)), 'by' => 'name', 'badPhone' => $badPhone];
            }
        }

        return ['ids' => [], 'by' => null, 'badPhone' => $badPhone];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int, 2: int} [not on Credo, outside the period, legacy credits] */
    private function portalOnly(array $rows, array $matchedPaymentIds): array
    {
        $period = $this->ctx['period'];
        if ($period === null) {
            return [[], 0, 0];
        }
        $online = Payment::query()->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('payments.status', 'COMPLETED')->where('payments.is_test_mode', false)
            ->where(fn ($q) => $q->whereNull('payments.gateway')->orWhere('payments.gateway', '!=', 'LEGACY'))
            ->where(fn ($q) => $q->where('payments.gateway', 'credo')->orWhereNotNull('payments.gateway_transaction_id')->orWhere('payments.method', 'GATEWAY'));
        $from = Carbon::parse($period['from'])->startOfDay();
        $to = Carbon::parse($period['to'])->endOfDay();
        $outside = (clone $online)->where(fn ($q) => $q->where('payments.paid_at', '<', $from)->orWhere('payments.paid_at', '>', $to))->count();
        $inside = (clone $online)->whereBetween('payments.paid_at', [$from, $to])->whereNotIn('payments.id', array_keys($matchedPaymentIds) ?: [0])
            ->orderBy('payments.paid_at')->get(['payments.*', 'invoices.user_id', 'invoices.invoice_number']);
        $legacy = Payment::query()->where('gateway', 'LEGACY')->where('status', 'COMPLETED')->count();

        $list = $inside->map(function ($p) {
            $decision = $this->ctx['decisions']['PORTAL_PAYMENT'][(string) $p->id] ?? null;

            return [
                'payment' => $this->paymentSummary($p),
                'person' => $this->person((int) $p->user_id, 'the portal payment'),
                'explanation' => 'Completed on the portal as an online (Credo) payment, but no line in the Credo export has its reference ('.$p->reference_number.($p->gateway_transaction_id ? ' / '.$p->gateway_transaction_id : '').').',
                'decision' => $decision !== null ? ['action' => $decision->action, 'by' => $this->userName($decision->decided_by), 'at' => Carbon::parse($decision->updated_at)->toIso8601String()] : null,
            ];
        })->values()->all();

        return [$list, $outside, $legacy];
    }

    // ------------------------------------------------------------- helpers

    private function latestPlan(): array
    {
        $current = $this->current();
        abort_if($current === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Upload a Credo export first.');

        return $current['plan'];
    }

    private function decide(string $kind, array $keys, string $action, User $actor): int
    {
        $n = 0;
        foreach (array_unique(array_filter($keys)) as $key) {
            DB::table('credo_export_decisions')->updateOrInsert(['kind' => $kind, 'item_key' => (string) $key],
                ['action' => $action, 'decided_by' => $actor->id, 'updated_at' => now(), 'created_at' => now()]);
            $n++;
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'CredoExportDecision', 'entityId' => null,
            'newValues' => ['kind' => $kind, 'action' => $action, 'keys' => array_values($keys)]]);

        return $n;
    }

    /** @return list<array<string, mixed>> the person's invoices, the likeliest for this amount first */
    private function invoicesFor(int $userId, float $amount): array
    {
        $rows = DB::table('invoices')->leftJoin('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'invoices.session_id')
            ->where('invoices.user_id', $userId)->where('invoices.status', '!=', 'CANCELLED')
            ->get(['invoices.id', 'invoices.invoice_number', 'invoices.amount', 'invoices.amount_paid', 'invoices.status', 'invoices.fee_type_id', 'fee_types.name as fee', 'fee_types.category', 'fee_types.amount as fee_amount', 'academic_sessions.name as session']);

        return $rows->map(function ($i) use ($amount) {
            // Old-portal invoice with no recorded amount (₦0): judge it by its fee type's price.
            $unknown = (float) $i->amount <= 0;
            $due = $unknown ? (float) $i->fee_amount : (float) $i->amount - (float) $i->amount_paid;
            $price = $unknown ? (float) $i->fee_amount : (float) $i->amount;

            return [
                'id' => (int) $i->id,
                'number' => $i->invoice_number,
                'feeTypeId' => $i->fee_type_id !== null ? (int) $i->fee_type_id : null,
                'fee' => $i->fee,
                'category' => $i->category,
                'session' => $i->session,
                'amount' => number_format((float) $i->amount, 2, '.', ''),
                'paid' => number_format((float) $i->amount_paid, 2, '.', ''),
                'amountUnknown' => $unknown,
                'status' => $i->status,
                'fits' => $this->same($price, $amount) || $due + 0.01 >= $amount,
                'score' => ($this->same($price, $amount) ? 4 : 0) + ($due + 0.01 >= $amount ? 2 : 0) + ($i->status !== 'PAID' || $unknown ? 1 : 0),
            ];
        })->sortByDesc('score')->values()->map(function ($i, $n) {
            $i['suggested'] = $n === 0 && $i['fits'];
            unset($i['score'], $i['fits']);

            return $i;
        })->all();
    }

    /** @var array<int|string, list<object>>|null fee types per major-program scope, for this request */
    private ?array $feeTypeCache = null;

    /**
     * Fee types the person has no open invoice for, to add the payment on a
     * new invoice (2026-11-26): in their major program's scope, the ones whose
     * price is this amount first. One is suggested when they have no fitting invoice.
     *
     * @param  list<array<string, mixed>>  $invoices
     * @return list<array<string, mixed>>
     */
    private function feeTypesFor(int $userId, float $amount, array $invoices): array
    {
        $mp = DB::table('students')->join('programs', 'programs.id', '=', 'students.program_id')->where('students.user_id', $userId)->value('programs.major_program_id')
            ?? DB::table('admission_program_choices')->join('programs', 'programs.id', '=', 'admission_program_choices.program_id')->where('admission_program_choices.user_id', $userId)->orderByDesc('admission_program_choices.id')->value('programs.major_program_id');
        $this->feeTypeCache ??= [];
        $key = (string) $mp;
        $this->feeTypeCache[$key] ??= DB::table('fee_types')->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'fee_types.session_id')
            ->when($mp !== null, fn ($q) => $q->where(fn ($w) => $w->where('fee_types.major_program_id', $mp)->orWhereNull('fee_types.major_program_id')))
            ->get(['fee_types.id', 'fee_types.name', 'fee_types.category', 'fee_types.amount', 'fee_types.is_active', 'academic_sessions.name as session'])->all();

        $has = collect($invoices)->pluck('feeTypeId')->filter()->map(fn ($id) => (int) $id)->flip();
        $list = collect($this->feeTypeCache[$key])->reject(fn ($f) => $has->has((int) $f->id))
            ->map(fn ($f) => [
                'id' => (int) $f->id,
                'name' => $f->name,
                'category' => $f->category,
                'session' => $f->session,
                'amount' => number_format((float) $f->amount, 2, '.', ''),
                'isActive' => (bool) $f->is_active,
                'score' => ($this->same((float) $f->amount, $amount) ? 4 : 0) + ($f->is_active ? 1 : 0),
            ])->sortByDesc('score')->values();
        $noFit = ! collect($invoices)->contains('suggested', true);

        return $list->map(function ($f, $n) use ($noFit, $amount) {
            $f['suggested'] = $noFit && $n === 0 && $this->same((float) $f['amount'], $amount);
            unset($f['score']);

            return $f;
        })->all();
    }

    /** The person's open invoice for the fee type, else a new one for this receipt. */
    private function invoiceForFeeType(int $userId, int $feeTypeId, float $amount, ?string $date, User $actor): object
    {
        $existing = DB::table('invoices')->where('user_id', $userId)->where('fee_type_id', $feeTypeId)
            ->where('status', '!=', 'CANCELLED')->orderByDesc('id')->first(['id', 'user_id', 'invoice_number']);
        if ($existing !== null) {
            return $existing;
        }
        $fee = DB::table('fee_types')->where('id', $feeTypeId)->first(['id', 'category', 'amount', 'session_id']);
        // One-off fees were paid in full at the price of the day; others at the fee's price (never below what was paid).
        $price = in_array($fee->category, ['APPLICATION', 'ACCEPTANCE'], true) || (float) $fee->amount <= 0 ? $amount : max((float) $fee->amount, $amount);
        $number = substr(sprintf('CRX-%d-%s-%s', $userId, substr((string) $fee->category, 0, 3), strtoupper(Str::random(6))), 0, 30);
        $id = DB::table('invoices')->insertGetId([
            'user_id' => $userId,
            'student_id' => DB::table('students')->where('user_id', $userId)->value('id'),
            'session_id' => $fee->session_id,
            'invoice_number' => $number,
            'fee_type_id' => $fee->id,
            'amount' => $price,
            'amount_paid' => 0,
            'due_date' => $date ? Carbon::parse($date) : now(),
            'status' => 'PENDING',
            'issued_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'Invoice', 'entityId' => $id,
            'newValues' => ['source' => 'CREDO_EXPORT', 'feeTypeId' => $fee->id, 'amount' => $price, 'invoiceNumber' => $number]]);

        return (object) ['id' => $id, 'user_id' => $userId, 'invoice_number' => $number];
    }

    private function baseRow(array $row, ?int $userId = null): array
    {
        return [
            'line' => $row['line'],
            'date' => $row['date'],
            // The session the payment date falls in (2026-11-25), for the payer's major program.
            'session' => $this->sessionOf($row['date'], $userId),
            'paymentRef' => $row['paymentRef'],
            'transRef' => $row['transRef'],
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'debited' => $row['debited'],
            'settled' => $row['settled'],
            'status' => $row['status'],
            'method' => $row['method'],
            'serviceCode' => $row['serviceCode'],
        ];
    }

    private function otherRow(array $row, string $reason, string $explanation, ?object $payment = null): array
    {
        return $this->baseRow($row, $payment !== null ? (int) $payment->user_id : null) + ['reason' => $reason, 'explanation' => $explanation, 'payment' => $payment !== null ? $this->paymentSummary($payment) : null];
    }

    private function paymentSummary(object $p): array
    {
        return [
            'id' => (int) $p->id,
            'reference' => $p->reference_number,
            'gatewayReference' => $p->gateway_transaction_id,
            'amount' => number_format((float) $p->amount, 2, '.', ''),
            'status' => $p->status,
            'gateway' => $p->gateway,
            'paidAt' => $p->paid_at ? Carbon::parse($p->paid_at)->toIso8601String() : null,
            'invoiceId' => (int) $p->invoice_id,
            'invoiceNumber' => $p->invoice_number ?? null,
            'session' => isset($p->session_id) && $p->session_id !== null ? ['id' => (int) $p->session_id, 'name' => $this->sessionName((int) $p->session_id)] : null,
        ];
    }

    /** @return array{id: int, name: string|null}|null the session $date falls in, for $userId's major program */
    private function sessionOf(?string $date, ?int $userId): ?array
    {
        if ($date === null) {
            return null;
        }
        $mp = $userId !== null ? DB::table('students')->join('programs', 'programs.id', '=', 'students.program_id')->where('students.user_id', $userId)->value('programs.major_program_id') : null;
        $id = app(PaymentSessionResolver::class)->forDate(Carbon::parse($date), $mp !== null ? (int) $mp : null);

        return $id !== null ? ['id' => $id, 'name' => $this->sessionName($id)] : null;
    }

    private function sessionName(int $id): ?string
    {
        return $this->ctx['sessionNames'][$id] ??= DB::table('academic_sessions')->where('id', $id)->value('name');
    }

    private function person(int $userId, ?string $by): array
    {
        $u = $this->ctx['names_by_id'][$userId] ?? DB::table('users')->where('id', $userId)->first(['id', 'email', 'first_name', 'last_name', 'phone_number']);

        return [
            'id' => $userId,
            'name' => $u ? trim($u->first_name.' '.$u->last_name) : null,
            'email' => $u->email ?? null,
            'matricNumber' => DB::table('students')->where('user_id', $userId)->value('matric_number'),
            'matchedBy' => $by,
        ];
    }

    private function userName(mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $u = DB::table('users')->where('id', $id)->first(['first_name', 'last_name', 'email']);

        return $u ? (trim($u->first_name.' '.$u->last_name) ?: $u->email) : null;
    }

    /** Last 10 digits of a Nigerian number; null when unusable (too short, or spoilt by Excel as 9.07E+11). */
    private function phone(string $raw): ?string
    {
        if ($raw === '' || stripos($raw, 'e+') !== false) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }

    private function money(string $v): float
    {
        return (float) str_replace([',', '₦', ' '], '', $v);
    }

    /** Credo's export dates are month/day/year ("4/30/2024 13:32"). */
    private function date(string $v): ?string
    {
        if ($v === '') {
            return null;
        }
        foreach (['!n/j/Y G:i', '!n/j/Y G:i:s', '!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $format) {
            try {
                $d = Carbon::createFromFormat($format, $v);
                if ($d instanceof Carbon) {
                    return $d->toIso8601String();
                }
            } catch (Throwable) {
                // try the next format
            }
        }
        try {
            return Carbon::parse($v)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.01;
    }
}
