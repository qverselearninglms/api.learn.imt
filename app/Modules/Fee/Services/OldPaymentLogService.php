<?php

namespace App\Modules\Fee\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\LegacyMigration\Support\FeeTypes;
use App\Modules\LegacyMigration\Support\LegacyCurrentSession;
use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The old portal's payment_logs table, exported from phpMyAdmin (or
 * mysqldump) and uploaded on Payment Checks (2026-11-19).
 *
 * Every paid receipt (one per Credo reference) is matched to the migrated
 * person (old applicant id through the migration's id map, else the old
 * row's email or reg number) and to the invoice the migration made for that
 * fee and session. Applying it:
 *  - REPLACES_ADJUSTMENT: the fee was credited as an old-portal adjustment
 *    with no Credo receipt; the receipt becomes its own payment and the
 *    adjustment shrinks by the same amount (the total paid does not change);
 *  - ADDS_TO_INVOICE: the receipt is added and the balance goes down;
 *  - NEW_INVOICE: nothing was credited for that fee; a paid invoice is made,
 *    as the payments step would have.
 * Anything that cannot be matched with certainty is listed for review and
 * never applied: a reference logged for different people, a reference
 * already recorded for someone else, an unknown person or fee, a receipt
 * that would pay more than is owed. Applying twice changes nothing: applied
 * receipts are then "already recorded".
 */
final class OldPaymentLogService
{
    public const ACTIONS = ['REPLACES_ADJUSTMENT', 'ADDS_TO_INVOICE', 'NEW_INVOICE', 'ADD_ANYWAY'];

    private const REQUIRED = ['id', 'user_id', 'payment_type', 'amount', 'reference', 'status'];

    private const DEFAULT_COLUMNS = ['id', 'user_id', 'payment_type', 'amount', 'reference', 'status', 'mode', 'academic_session', 'academic_semester', 'created_at', 'updated_at', 'deleted_at'];

    private const LABELS = ['APPLICATION' => 'Application fee', 'ACCEPTANCE' => 'Acceptance fee', 'TUITION' => 'Tuition'];

    /** @var array<string, mixed> */
    private array $cache = [];

    /** @var array<string, object> reference => Bursary's decision */
    private array $decisions = [];

    /** @var array<int, int> payment ids this tool applied => index */
    private array $applied = [];

    /** @var array<int, array<string, bool>> old id => references logged for it */
    private array $refsByOld = [];

    public function __construct(private readonly AuditService $audit)
    {
    }

    // ------------------------------------------------------------------ upload

    public function upload(UploadedFile $file, User $actor): array
    {
        $sql = (string) file_get_contents($file->getRealPath());
        $rows = $this->parse($sql);

        $id = DB::table('legacy_payment_log_uploads')->insertGetId([
            'file_name' => mb_substr($file->getClientOriginalName() ?: 'payment_logs.sql', 0, 255),
            'sha256' => hash('sha256', $sql),
            'row_count' => count($rows),
            'rows' => json_encode($rows),
            'uploaded_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPLOAD_OLD_PAYMENT_LOG', 'entityType' => 'LegacyPaymentLogUpload', 'entityId' => $id, 'newValues' => ['rows' => count($rows)]]);

        return $this->current();
    }

    /** The latest upload with its matching, worked out now (so it is always current). */
    public function current(): ?array
    {
        $upload = DB::table('legacy_payment_log_uploads')->orderByDesc('id')->first();
        if ($upload === null) {
            return null;
        }
        $rows = json_decode((string) $upload->rows, true) ?: [];

        return [
            'upload' => [
                'id' => (int) $upload->id,
                'fileName' => $upload->file_name,
                'rows' => (int) $upload->row_count,
                'uploadedAt' => \Illuminate\Support\Carbon::parse($upload->created_at)->toIso8601String(),
                'uploadedBy' => $this->name($upload->uploaded_by),
                'appliedAt' => $upload->applied_at ? \Illuminate\Support\Carbon::parse($upload->applied_at)->toIso8601String() : null,
                'appliedBy' => $this->name($upload->applied_by),
                'lastResult' => $upload->result ? json_decode((string) $upload->result, true) : null,
            ],
            'plan' => $this->plan($rows),
        ];
    }

    /**
     * Reads the INSERT statements of a phpMyAdmin / mysqldump export of
     * payment_logs (with or without the column list).
     *
     * @return list<array<string, mixed>>
     */
    public function parse(string $sql): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['file' => $m]);
        if (! preg_match('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?payment_logs`?/i', $sql)) {
            $fail('This file has no payment_logs rows. In phpMyAdmin open the old database, click the payment_logs table, then Export → Quick → SQL.');
        }
        $tableColumns = self::DEFAULT_COLUMNS;
        if (preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?payment_logs`?\s*\((.*?)\)\s*(?:ENGINE|;)/is', $sql, $m)) {
            preg_match_all('/^\s*`([a-z0-9_]+)`/im', $m[1], $c);
            if (count($c[1]) > 0) {
                $tableColumns = $c[1];
            }
        }

        $rows = [];
        $offset = 0;
        $pattern = '/INSERT\s+(?:IGNORE\s+)?INTO\s+`?payment_logs`?\s*(?:\(([^)]*)\))?\s*VALUES\s*/i';
        while (preg_match($pattern, $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $columns = isset($m[1]) && $m[1][1] >= 0 && trim($m[1][0]) !== ''
                ? array_map(fn ($c) => trim($c, " `\t\r\n"), explode(',', $m[1][0]))
                : $tableColumns;
            [$tuples, $offset] = $this->tuples($sql, $m[0][1] + strlen($m[0][0]));
            foreach ($tuples as $t) {
                if (count($t) !== count($columns)) {
                    $fail('A row in the file has ' . count($t) . ' values for ' . count($columns) . ' columns. Export the table again.');
                }
                $rows[] = array_combine($columns, $t);
            }
        }
        if ($rows === []) {
            $fail('The file has no payment_logs rows.');
        }
        $missing = array_diff(self::REQUIRED, array_keys($rows[0]));
        if ($missing !== []) {
            $fail('This is not the payment_logs table: the columns ' . implode(', ', $missing) . ' are missing.');
        }
        $ids = array_column($rows, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            $fail('The same payment_logs id appears twice in the file. Export the table again.');
        }

        return $rows;
    }

    /** @return array{0: list<list<?string>>, 1: int} the value tuples from $i to the end of the statement */
    private function tuples(string $s, int $i): array
    {
        $n = strlen($s);
        $tuples = [];
        $ws = function () use ($s, $n, &$i) {
            while ($i < $n && ctype_space($s[$i])) {
                $i++;
            }
        };
        $bad = fn () => throw ValidationException::withMessages(['file' => "The file could not be read near character $i. Export the table again as SQL."]);
        while (true) {
            $ws();
            if ($i >= $n || $s[$i] !== '(') {
                $bad();
            }
            $i++;
            $values = [];
            while (true) {
                $ws();
                if ($i < $n && $s[$i] === "'") {
                    $i++;
                    $buf = '';
                    while ($i < $n) {
                        $c = $s[$i];
                        if ($c === '\\' && $i + 1 < $n) {
                            $next = $s[$i + 1];
                            $buf .= match ($next) { 'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1A", default => $next };
                            $i += 2;

                            continue;
                        }
                        if ($c === "'") {
                            if ($i + 1 < $n && $s[$i + 1] === "'") {
                                $buf .= "'";
                                $i += 2;

                                continue;
                            }
                            $i++;

                            break;
                        }
                        $buf .= $c;
                        $i++;
                    }
                    $values[] = $buf;
                } else {
                    $start = $i;
                    while ($i < $n && $s[$i] !== ',' && $s[$i] !== ')') {
                        $i++;
                    }
                    $raw = trim(substr($s, $start, $i - $start));
                    $values[] = strtoupper($raw) === 'NULL' ? null : $raw;
                }
                $ws();
                if ($i < $n && $s[$i] === ',') {
                    $i++;

                    continue;
                }
                if ($i < $n && $s[$i] === ')') {
                    $i++;

                    break;
                }
                $bad();
            }
            $tuples[] = $values;
            $ws();
            if ($i < $n && $s[$i] === ',') {
                $i++;

                continue;
            }
            if ($i < $n && $s[$i] === ';') {
                $i++;
            }

            return [$tuples, $i];
        }
    }

    // -------------------------------------------------------------------- plan

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function plan(array $rows): array
    {
        $this->cache = [];
        $this->decisions = \Illuminate\Support\Facades\Schema::hasTable('legacy_payment_log_decisions')
            ? DB::table('legacy_payment_log_decisions')->get()->keyBy('reference_key')->all() : [];
        $this->applied = DB::table('audit_logs')->where('action', 'APPLY_OLD_PAYMENT_LOG')->where('entity_type', 'Payment')
            ->pluck('entity_id')->map(fn ($v) => (int) $v)->flip()->all();
        $this->refsByOld = [];
        foreach ($rows as $r) {
            $this->refsByOld[(int) $r['user_id']][Str::lower(trim((string) $r['reference']))] = true;
        }
        $types = config('legacy_migration.payment_types');
        $paidStatuses = config('legacy_migration.paid_statuses');

        $ignored = [];
        $groups = [];
        $paidRefs = [];
        foreach ($rows as $r) {
            if (! empty($r['deleted_at']) || ! in_array(Str::lower(trim((string) $r['status'])), $paidStatuses, true)) {
                continue;
            }
            $paidRefs[Str::lower(trim((string) $r['reference']))] = true;
        }
        foreach ($rows as $r) {
            $ref = trim((string) $r['reference']);
            $refKey = Str::lower($ref);
            $base = ['legacyId' => (int) $r['id'], 'oldUserId' => (int) $r['user_id'], 'reference' => $ref, 'amount' => (float) $r['amount'], 'paymentType' => (string) $r['payment_type'], 'status' => (string) $r['status'], 'date' => $r['created_at'] ?? null];
            if (! empty($r['deleted_at'])) {
                $ignored[] = $base + ['reason' => 'Deleted on the old portal.'];

                continue;
            }
            if (! in_array(Str::lower(trim((string) $r['status'])), $paidStatuses, true)) {
                $ignored[] = $base + ['reason' => isset($paidRefs[$refKey]) && $refKey !== ''
                    ? 'An unfinished attempt; the paid row with the same reference is used.'
                    : 'Not paid on the old portal (status "' . $r['status'] . '"). Nothing to credit.'];

                continue;
            }
            $groups[$refKey === '' ? 'no-ref-' . $r['id'] : $refKey][] = $r;
        }

        $receipts = [];
        $reserved = ['adj' => [], 'bal' => [], 'new' => []];
        foreach ($groups as $refKey => $groupRows) {
            $first = $groupRows[0];
            $byPerson = [];
            foreach ($groupRows as $r) {
                $byPerson[(int) $r['user_id']][] = $r;
            }
            // Repeats of the same receipt for the same person: counted once.
            foreach ($byPerson as $oldUserId => $personRows) {
                foreach (array_slice($personRows, 1) as $dup) {
                    $ignored[] = ['legacyId' => (int) $dup['id'], 'oldUserId' => (int) $dup['user_id'], 'reference' => (string) $dup['reference'], 'amount' => (float) $dup['amount'], 'paymentType' => (string) $dup['payment_type'], 'status' => (string) $dup['status'], 'date' => $dup['created_at'] ?? null,
                        'reason' => 'The old portal logged the same receipt again (row #' . $personRows[0]['id'] . '); counted once.'];
                }
            }
            $people = [];
            foreach (array_keys($byPerson) as $oldUserId) {
                $people[$oldUserId] = $this->person($oldUserId, $byPerson[$oldUserId][0]['created_at'] ?? null);
            }
            $category = $types[Str::lower(trim((string) $first['payment_type']))] ?? null;
            $session = $category === 'TUITION' ? (LegacyValues::session($first['academic_session'] ?? null) ?? Lookups::sessionForDate($first['created_at'] ?? null)) : null;
            $amounts = array_unique(array_map(fn ($r) => (float) $r['amount'], $groupRows));
            $receipt = [
                'key' => $refKey,
                'reference' => trim((string) $first['reference']),
                'legacyIds' => array_values(array_map(fn ($p) => (int) $p[0]['id'], $byPerson)),
                'oldUserIds' => array_keys($byPerson),
                'amount' => (float) $first['amount'],
                'paymentType' => (string) $first['payment_type'],
                'fee' => $category !== null ? self::LABELS[$category] : null,
                'category' => $category,
                'session' => $session,
                'date' => $first['created_at'] ?? null,
                'person' => null,
                'invoice' => null,
                'outcome' => null,
                'action' => false,
                'message' => '',
                'undoPaymentId' => null,
                'decision' => null,
            ];
            $receipts[] = $this->decide($receipt, $people, $amounts, $reserved);
        }

        $summary = ['fileRows' => count($rows), 'paidRows' => array_sum(array_map('count', $groups)), 'receipts' => count($receipts), 'ignored' => count($ignored), 'byOutcome' => [], 'toApply' => 0, 'toApplyAmount' => 0.0, 'review' => 0, 'recorded' => 0, 'paidTotal' => 0.0];
        foreach ($receipts as $r) {
            $summary['byOutcome'][$r['outcome']] = ($summary['byOutcome'][$r['outcome']] ?? 0) + 1;
            $summary['paidTotal'] += $r['amount'];
            if ($r['action']) {
                $summary['toApply']++;
                $summary['toApplyAmount'] += $r['amount'];
            } elseif ($r['outcome'] === 'RECORDED') {
                $summary['recorded']++;
            } else {
                $summary['review']++;
            }
        }
        $order = ['REPLACES_ADJUSTMENT' => 0, 'ADDS_TO_INVOICE' => 1, 'NEW_INVOICE' => 2, 'ADD_ANYWAY' => 3, 'RECORDED' => 9];
        usort($receipts, fn ($a, $b) => [$order[$a['outcome']] ?? 5, $a['date']] <=> [$order[$b['outcome']] ?? 5, $b['date']]);

        return ['summary' => $summary, 'receipts' => $receipts, 'ignored' => $ignored];
    }

    /**
     * @param  array<int, ?array>  $people  old id => person, ['ambiguous' => [...]] or null
     */
    private function decide(array $receipt, array $people, array $amounts, array &$reserved): array
    {
        $review = function (string $outcome, string $message) use (&$receipt) {
            $receipt['outcome'] = $outcome;
            $receipt['message'] = $message;

            return $receipt;
        };
        $decision = $this->decisions[$receipt['key']] ?? null;
        if ($decision !== null) {
            $receipt['decision'] = ['action' => $decision->action, 'note' => $decision->note, 'by' => $this->name($decision->created_by),
                'at' => \Illuminate\Support\Carbon::parse($decision->created_at)->toIso8601String(), 'person' => $decision->user_id ? $this->name($decision->user_id) : null];
            if ($decision->action === 'PERSON' && $decision->user_id !== null) {
                $u = DB::table('users')->where('id', $decision->user_id)->first(['id', 'first_name', 'last_name', 'email']);
                if ($u !== null) {
                    $people = [array_key_first($people) => ['id' => (int) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'email' => $u->email, 'matchedBy' => 'Bursary\'s choice (' . ($this->name($decision->created_by) ?? 'staff') . ')']];
                }
            }
        }
        $mismatch = array_filter($people, fn ($p) => isset($p['mismatch']));
        $ambiguous = array_filter($people, fn ($p) => isset($p['ambiguous']));
        $found = array_filter($people, fn ($p) => isset($p['id']));
        $distinct = array_unique(array_map(fn ($p) => $p['id'], $found));
        if (count($distinct) === 1) {
            $receipt['person'] = reset($found);
        }

        // Already in this portal (as its own payment, or matched to an old-portal adjustment by a Credo check).
        if ($receipt['reference'] !== '') {
            $existing = DB::table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->whereIn('payments.status', ['COMPLETED', 'REVIEW'])
                ->where(fn ($w) => $w->whereRaw('LOWER(payments.gateway_transaction_id) = ?', [$receipt['key']])->orWhereRaw('LOWER(payments.reference_number) = ?', [$receipt['key']]))
                ->get(['payments.id', 'payments.amount', 'payments.gateway', 'invoices.id as invoice_id', 'invoices.user_id']);
            if ($existing->isNotEmpty()) {
                // Not identified from the file but credited here: it is credited (a Credo reference is one payment).
                // Recorded for an account the old person does not match (a wrong merge): flagged, with Undo when this tool applied it.
                $wrong = $existing->first(fn ($e) => in_array((int) $e->user_id, array_map(fn ($m) => $m['mismatch']['id'], $mismatch), true));
                if ($wrong !== null && $found === []) {
                    $m = reset($mismatch);
                    $receipt['person'] = $m['mismatch'];
                    $receipt['invoice'] = $this->invoiceSummary((int) $wrong->invoice_id);
                    $receipt['undoPaymentId'] = isset($this->applied[(int) $wrong->id]) ? (int) $wrong->id : null;

                    return $review('WRONG_PERSON', "Recorded for {$m['mismatch']['name']} ({$m['mismatch']['email']}), but the old record is {$m['old']}. Probably two people merged into one account (shared reg number)."
                        . ($receipt['undoPaymentId'] ? ' Undo it, then use “Credit to…” to credit the right person.' : ' It was recorded by the migration: ask support to move it.'));
                }
                $candidateIds = array_merge($distinct, ...array_map(fn ($a) => array_column($a['ambiguous'], 'id'), array_values($ambiguous)));
                $mine = $existing->first(fn ($e) => in_array((int) $e->user_id, $candidateIds, true)) ?? ($distinct === [] && $ambiguous === [] && $mismatch === [] ? $existing->first() : null);
                if ($mine !== null) {
                    $receipt['undoPaymentId'] = isset($this->applied[(int) $mine->id]) ? (int) $mine->id : null;
                    $receipt['person'] = collect($found)->first(fn ($p) => $p['id'] === (int) $mine->user_id)
                        ?? ['id' => (int) $mine->user_id, 'name' => (string) $this->name($mine->user_id), 'email' => DB::table('users')->where('id', $mine->user_id)->value('email'), 'matchedBy' => 'the payment already recorded here'];
                    $receipt['invoice'] = $this->invoiceSummary((int) $mine->invoice_id);
                    $receipt['outcome'] = 'RECORDED';
                    $receipt['message'] = $mine->gateway === 'LEGACY'
                        ? "Already matched: the old-portal adjustment #{$mine->id} was confirmed with this reference."
                        : "Already recorded here as payment #{$mine->id}.";

                    return $receipt;
                }
                $other = $existing->first();

                return $review('RECORDED_FOR_OTHER', "This reference is already recorded for someone else here ({$this->name($other->user_id)}, payment #{$other->id}). Check which of them paid before changing anything.");
            }
        } else {
            return $review('NO_REFERENCE', 'Paid on the old portal with no reference. Bursary confirms it against the bank statement.');
        }

        if ($decision !== null && $decision->action === 'HOLD') {
            return $review('ON_HOLD', 'Undone' . ($receipt['decision']['by'] ? ' by ' . $receipt['decision']['by'] : '') . '. Not applied again until you choose the person with “Credit to…”.');
        }
        if ($mismatch !== [] && $found === []) {
            $m = reset($mismatch);

            return $review('IDENTITY_MISMATCH', "The old record is {$m['old']}, but it was migrated into the account of {$m['mismatch']['name']} ({$m['mismatch']['email']}): neither the email nor the name match. Probably two people merged into one account (shared reg number). Not applied.");
        }
        if ($ambiguous !== []) {
            $who = implode(' or ', array_map(fn ($c) => "{$c['name']} ({$c['email']}, {$c['matchedBy']})", reset($ambiguous)['ambiguous']));

            return $review('AMBIGUOUS_PERSON', 'Old id #' . array_key_first($ambiguous) . " is used by two different people in the old portal: $who. Not applied: check at Credo who paid.");
        }
        // Logged for more than one old id: fine when they are the same person here.
        if (count($people) > 1 && ! (count($found) === count($people) && count($distinct) === 1)) {
            $who = implode(', ', array_map(fn ($id) => '#' . $id . (isset($people[$id]['name']) ? ' (' . $people[$id]['name'] . ')' : ''), array_keys($people)));

            return $review('SHARED_REFERENCE', "The old portal logged this one Credo payment for different people: $who. Only one of them can have paid it. Check at Credo who paid, then credit that person.");
        }
        if ($receipt['person'] === null) {
            return $review('NO_PERSON', $this->oldPerson((int) $receipt['oldUserIds'][0]));
        }
        if (count($amounts) > 1) {
            return $review('AMOUNT_DIFFERS', 'The old portal logged this reference with different amounts (₦' . implode(', ₦', array_map(fn ($a) => number_format($a), $amounts)) . '). Check the amount at Credo.');
        }
        if ($receipt['category'] === null) {
            return $review('UNKNOWN_FEE', "Unknown fee \"{$receipt['paymentType']}\": it is not an application, acceptance or tuition payment.");
        }

        $userId = $receipt['person']['id'];
        $amount = $receipt['amount'];
        [$invoice, $note] = $this->invoiceFor($userId, $receipt['category'], $receipt['session']);
        if ($invoice === null) {
            $key = "$userId:{$receipt['category']}:" . ($receipt['session'] ?? '-');
            $fee = $this->feeTypeFor($receipt['category'], $receipt['session'], false);
            if ($fee === false) {
                return $review('NO_FEE_TYPE', "There is no {$receipt['fee']} fee type for " . ($receipt['session'] ?? 'this fee') . ' in Fee Management. Create it, then upload again.');
            }
            $receipt['outcome'] = 'NEW_INVOICE';
            $receipt['action'] = true;
            $receipt['message'] = isset($reserved['new'][$key])
                ? 'Added to the new paid ' . $receipt['fee'] . ($receipt['session'] ? " {$receipt['session']}" : '') . ' invoice made for the receipt above (another receipt for the same fee).'
                : 'Nothing was credited for this fee yet. A paid ' . $receipt['fee'] . ($receipt['session'] ? " {$receipt['session']}" : '') . ' invoice is made with this receipt, so they are not charged for it.';
            $reserved['new'][$key] = true;

            return $receipt;
        }

        $receipt['invoice'] = $this->invoiceSummary((int) $invoice->id);
        $adjustment = (float) DB::table('payments')->where('invoice_id', $invoice->id)->where('gateway', 'LEGACY')->where('status', 'COMPLETED')->sum('amount')
            - ($reserved['adj'][$invoice->id] ?? 0);
        $balance = (float) $invoice->amount - (float) $invoice->amount_paid - ($reserved['bal'][$invoice->id] ?? 0);
        $prefix = $note ? "$note " : '';

        if ($adjustment > 0.005) {
            $fromAdjustment = min($amount, $adjustment);
            $extra = round($amount - $fromAdjustment, 2);
            if ($extra > $balance + 0.5) {
                if ($decision !== null && $decision->action === 'ADD_ANYWAY') {
                    return $this->addAnyway($receipt, $invoice, $reserved);
                }

                return $review('MORE_THAN_OWED', $prefix . '₦' . number_format($amount) . ' is more than this fee still has to prove (₦' . number_format($adjustment) . ' unproven old-portal money, ₦' . number_format(max(0, $balance)) . ' balance). Possibly paid twice: check at Credo and refund if so.');
            }
            $reserved['adj'][$invoice->id] = ($reserved['adj'][$invoice->id] ?? 0) + $fromAdjustment;
            $reserved['bal'][$invoice->id] = ($reserved['bal'][$invoice->id] ?? 0) + $extra;
            $receipt['outcome'] = 'REPLACES_ADJUSTMENT';
            $receipt['action'] = true;
            $receipt['message'] = $prefix . 'This fee was credited from the old portal\'s "paid" flag with no Credo receipt. This receipt replaces ₦' . number_format($fromAdjustment) . ' of that unproven money' . ($extra > 0 ? ' and pays ₦' . number_format($extra) . ' of the balance' : '') . '. The total paid ' . ($extra > 0 ? 'goes up by ₦' . number_format($extra) : 'stays the same') . '.';

            return $receipt;
        }
        if ($balance + 0.5 >= $amount) {
            $reserved['bal'][$invoice->id] = ($reserved['bal'][$invoice->id] ?? 0) + $amount;
            $receipt['outcome'] = 'ADDS_TO_INVOICE';
            $receipt['action'] = true;
            $receipt['message'] = $prefix . 'Added to invoice ' . $invoice->invoice_number . '; the balance goes down by ₦' . number_format($amount) . '.';

            return $receipt;
        }
        // A one-off fee opened in this portal and still unpaid: the old receipt settles it at the old price.
        if ($receipt['category'] !== 'TUITION' && (float) $invoice->amount_paid <= 0 && ($reserved['bal'][$invoice->id] ?? 0) <= 0) {
            $reserved['bal'][$invoice->id] = (float) $invoice->amount;
            $receipt['outcome'] = 'ADDS_TO_INVOICE';
            $receipt['action'] = true;
            $receipt['message'] = $prefix . 'Paid on the old portal at the old price (₦' . number_format($amount) . '). Invoice ' . $invoice->invoice_number . ' (₦' . number_format((float) $invoice->amount) . ', unpaid) is settled at that amount, so they are not asked for the difference.';

            return $receipt;
        }

        if ($decision !== null && $decision->action === 'ADD_ANYWAY') {
            return $this->addAnyway($receipt, $invoice, $reserved);
        }

        return $review('ALREADY_PAID', $prefix . "This fee is already paid here (₦" . number_format((float) $invoice->amount_paid) . ' of ₦' . number_format((float) $invoice->amount) . ') with other receipts. This extra ₦' . number_format($amount) . ' receipt may be a second payment for the same fee: check at Credo and refund if so.');
    }

    private function addAnyway(array $receipt, object $invoice, array &$reserved): array
    {
        $reserved['bal'][$invoice->id] = ($reserved['bal'][$invoice->id] ?? 0) + $receipt['amount'];
        $receipt['outcome'] = 'ADD_ANYWAY';
        $receipt['action'] = true;
        $receipt['message'] = 'Bursary confirmed at Credo that this is a real payment for this fee' . ($receipt['decision']['note'] ? ' (“' . $receipt['decision']['note'] . '”)' : '') . '. It is added to invoice ' . $invoice->invoice_number . ' and the invoice amount goes up to what was paid.';

        return $receipt;
    }

    /**
     * Who an old payment_logs.user_id is. The old portal logged payments
     * against two tables over time: the student accounts table (users,
     * early payments) and the applicant table (application_payments,
     * later). Both are tried. A match must be the same person as the old
     * record (email or name); one that is not (a wrong merge, e.g. a shared
     * reg number) is never applied. When both tables give a different
     * person: the applicant whose own record holds this receipt's reference
     * wins; else the account that existed when it was paid; else review.
     *
     * @return array{id: int, name: string, email: ?string, matchedBy: string}|array{ambiguous: list<array>}|array{mismatch: array, old: string}|null
     */
    private function person(int $oldUserId, ?string $paidAt): ?array
    {
        $candidates = $this->cache["candidates:$oldUserId"] ??= $this->candidates($oldUserId);
        $good = array_values(array_filter($candidates, fn ($c) => $c['identity'] !== false));
        $byUser = [];
        foreach ($good as $c) {
            $byUser[$c['id']] ??= $c;
        }
        if (count($byUser) > 1) {
            $proven = array_filter($byUser, fn ($c) => $c['proof']);
            if (count($proven) === 1) {
                $byUser = $proven;
            } else {
                $paid = $paidAt !== null ? strtotime($paidAt) : false;
                $existed = array_filter($byUser, fn ($c) => $paid === false || $c['createdAt'] === null || ($t = strtotime((string) $c['createdAt'])) === false || $t <= $paid + 86400);
                if (count($existed) >= 1) {
                    $byUser = $existed;
                }
            }
        }
        if (count($byUser) > 1) {
            return ['ambiguous' => array_values($byUser)];
        }
        if (count($byUser) === 1) {
            $one = reset($byUser);

            return array_intersect_key($one, array_flip(['id', 'name', 'email', 'matchedBy']));
        }
        $bad = array_values(array_filter($candidates, fn ($c) => $c['identity'] === false));
        if ($bad !== []) {
            return ['mismatch' => array_intersect_key($bad[0], array_flip(['id', 'name', 'email', 'matchedBy'])), 'old' => $bad[0]['old']];
        }

        return null;
    }

    /** @return list<array{id: int, name: string, email: ?string, matchedBy: string, createdAt: ?string, identity: ?bool, proof: bool, old: string}> */
    private function candidates(int $oldUserId): array
    {
        $out = [];
        foreach (['users' => 'old student account', 'application_payments' => 'old applicant'] as $table => $label) {
            $row = $this->oldRow($table, $oldUserId);
            if ($table === 'users') {
                // Students only: staff and admins never paid fees.
                $isStudent = DB::table('legacy_id_map')->where('legacy_table', 'users')->where('legacy_id', (string) $oldUserId)->where('entity', 'student')->exists()
                    || Str::upper((string) ($row['role'] ?? '')) === 'STUDENT';
                if (! $isStudent) {
                    continue;
                }
            }
            $id = DB::table('legacy_id_map')->where('legacy_table', $table)->where('legacy_id', (string) $oldUserId)->where('entity', 'user')->value('new_id');
            $how = "$label #$oldUserId";
            if ($id === null && $row !== null) {
                // Merged as a duplicate: the old row's email, else reg number.
                $reg = trim((string) ($row['reg_number'] ?? ''));
                $email = LegacyValues::email($this->cleanEmail($row['email'] ?? null));
                if ($email !== null) {
                    $id = DB::table('users')->whereRaw('LOWER(email) = ?', [Str::lower($email)])->value('id');
                    $how = "$label #$oldUserId, email $email";
                }
                if ($id === null && $reg !== '') {
                    $id = DB::table('students')->whereRaw('LOWER(matric_number) = ?', [Str::lower($reg)])->value('user_id')
                        ?? DB::table('users')->where('username', Str::lower($reg))->value('id');
                    $how = "$label #$oldUserId, reg number $reg";
                }
            }
            if ($id === null) {
                continue;
            }
            $u = DB::table('users')->where('id', $id)->first(['id', 'first_name', 'middle_name', 'last_name', 'email', 'username']);
            if ($u === null) {
                continue;
            }
            $ownRef = Str::lower(trim((string) ($row['reference'] ?? '')));
            $out[] = [
                'id' => (int) $u->id,
                'name' => trim($u->first_name . ' ' . $u->last_name),
                'email' => $u->email,
                'matchedBy' => $how,
                'createdAt' => $row['created_at'] ?? null,
                'identity' => $this->sameIdentity($row, $u),
                'proof' => $table === 'application_payments' && $ownRef !== '' && isset($this->refsByOld[$oldUserId][$ownRef]),
                'old' => $this->describe($row, $label, $oldUserId),
            ];
        }

        return $out;
    }

    /** Is the account here the same person as the old record? Null when the old record is unknown. */
    private function sameIdentity(?array $row, object $u): ?bool
    {
        if ($row === null) {
            return null;
        }
        $oldEmail = Str::lower(trim((string) $this->cleanEmail($row['email'] ?? null)));
        if ($oldEmail !== '' && $oldEmail === Str::lower(trim((string) $u->email))) {
            return true;
        }
        $tokens = fn (array $parts) => array_values(array_filter(array_unique(preg_split('/[^a-z]+/', Str::lower(Str::ascii(implode(' ', $parts)))) ?: []), fn ($t) => strlen($t) >= 3));
        $old = $tokens([$row['first_name'] ?? '', $row['last_name'] ?? '', $row['surname'] ?? '', $row['other_name'] ?? '', $row['middle_name'] ?? '']);
        $new = $tokens([$u->first_name ?? '', $u->middle_name ?? '', $u->last_name ?? '']);
        if ($old === []) {
            return null; // no name to compare (and the email differs or is missing): unknown, not a mismatch
        }
        $overlap = 0;
        foreach ($old as $o) {
            foreach ($new as $n) {
                if ($o === $n || (strlen($o) >= 4 && strlen($n) >= 4 && (str_starts_with($o, $n) || str_starts_with($n, $o)))) {
                    $overlap++;

                    break;
                }
            }
        }
        $reg = trim((string) ($row['reg_number'] ?? ''));
        $sameReg = $reg !== '' && (Str::lower($reg) === Str::lower((string) $u->username)
            || DB::table('students')->where('user_id', $u->id)->whereRaw('LOWER(matric_number) = ?', [Str::lower($reg)])->exists());

        return $overlap >= 2 || ($overlap >= 1 && ($sameReg || count($old) === 1));
    }

    /** The migration marks some duplicate emails with a suffix such as "_copy". */
    private function cleanEmail(mixed $email): ?string
    {
        $e = trim((string) $email);

        return $e === '' ? null : preg_replace('/(_copy\d*|\.copy\d*)$/i', '', $e);
    }

    private function describe(?array $r, string $label, int $id): string
    {
        if ($r === null) {
            return "$label #$id";
        }
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? $r['surname'] ?? ''));

        return "$label #$id: " . (implode(', ', array_filter([$name ?: null, $r['email'] ?? null, isset($r['reg_number']) && $r['reg_number'] !== '' ? 'reg ' . $r['reg_number'] : null])) ?: 'no name or email');
    }

    /** One old row: from the archive copy, else the old database copy when it is reachable. */
    private function oldRow(string $table, int $id): ?array
    {
        return $this->cache["row:$table:$id"] ??= (function () use ($table, $id) {
            $json = DB::table('legacy_archive_rows')->where('legacy_table', $table)->where('legacy_id', (string) $id)->value('data');
            if ($json !== null) {
                return json_decode((string) $json, true) ?: null;
            }
            if (($this->cache['legacy-down'] ?? false) === true) {
                return null;
            }
            try {
                $r = DB::connection(config('legacy_migration.connection', 'legacy'))->table($table)->where('id', $id)->first();

                return $r ? array_diff_key((array) $r, array_flip(['password', 'remember_token', 'token'])) : null;
            } catch (Throwable) {
                $this->cache['legacy-down'] = true;

                return null;
            }
        })() ?: null;
    }

    /** What the old records say about this id, for a receipt nobody could be matched to. */
    private function oldPerson(int $oldUserId): string
    {
        $parts = [];
        foreach (['application_payments' => 'old applicant', 'users' => 'old account'] as $table => $label) {
            $r = $this->oldRow($table, $oldUserId);
            if ($r === null) {
                continue;
            }
            $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? $r['surname'] ?? ''));
            $parts[] = "$label #$oldUserId: " . (implode(', ', array_filter([$name ?: null, $r['email'] ?? null, $r['reg_number'] ?? null, isset($r['role']) ? 'role ' . $r['role'] : null, ! empty($r['deleted_at']) ? 'deleted on the old portal' : null])) ?: 'no name or email');
        }

        return $parts === [] ? "No old applicant or student account #$oldUserId exists in the old records." : implode('; ', $parts) . '. No matching account here.';
    }

    /** @return array{0: ?object, 1: ?string} the invoice for this person, fee and session, and how it was found */
    private function invoiceFor(int $userId, string $category, ?string $session): array
    {
        $cols = ['id', 'invoice_number', 'amount', 'amount_paid', 'status', 'fee_type_id', 'session_id'];
        $live = fn ($q) => $q->where('status', '!=', 'CANCELLED');

        // The invoice the migration made for exactly this fee and session.
        $key = "$userId:$category:" . ($session ?? '-');
        $id = DB::table('legacy_id_map')->where('legacy_table', 'invoice_key')->where('legacy_id', $key)->where('entity', 'invoice')->value('new_id');
        if ($id !== null && ($inv = DB::table('invoices')->where('id', $id)->where($live)->first($cols)) !== null) {
            return [$inv, null];
        }
        $tag = substr($category, 0, 3);
        if ($category !== 'TUITION') {
            $inv = DB::table('invoices')->where('user_id', $userId)->where('invoice_number', 'like', "LEG-$userId-$tag-%")->where($live)->orderBy('id')->first($cols)
                ?? DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
                    ->where('invoices.user_id', $userId)->where('fee_types.category', $category)->where('invoices.status', '!=', 'CANCELLED')
                    ->orderBy('invoices.id')->first(array_map(fn ($c) => "invoices.$c", $cols));

            return [$inv, null];
        }

        // Tuition: this session's invoice (migrated or opened here).
        $sessionId = $session !== null ? DB::table('academic_sessions')->where('name', $session)->value('id') : null;
        if ($sessionId !== null) {
            $inv = DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
                ->where('invoices.user_id', $userId)->where('fee_types.category', 'TUITION')->where('invoices.status', '!=', 'CANCELLED')
                ->where(fn ($w) => $w->where('invoices.session_id', $sessionId)->orWhere('fee_types.session_id', $sessionId))
                ->orderBy('invoices.id')->first(array_map(fn ($c) => "invoices.$c", $cols));
            if ($inv !== null) {
                return [$inv, null];
            }
        }
        // The old portal's session labels are unreliable: the person's one
        // migrated tuition invoice that still carries unproven old-portal money.
        $withAdjustment = DB::table('invoices')->where('user_id', $userId)->where('invoice_number', 'like', "LEG-$userId-TUI-%")->where($live)
            ->whereExists(fn ($q) => $q->from('payments')->whereColumn('payments.invoice_id', 'invoices.id')->where('payments.gateway', 'LEGACY')->where('payments.status', 'COMPLETED'))
            ->get($cols);
        if ($withAdjustment->count() === 1) {
            return [$withAdjustment->first(), 'Logged for ' . ($session ?? 'an unknown session') . '; matched to their old-portal tuition invoice ' . $withAdjustment->first()->invoice_number . ', the only one with unproven money.'];
        }

        return [null, null];
    }

    private function invoiceSummary(int $id): ?array
    {
        $i = DB::table('invoices')->leftJoin('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')->where('invoices.id', $id)
            ->first(['invoices.id', 'invoices.invoice_number', 'invoices.amount', 'invoices.amount_paid', 'invoices.status', 'fee_types.name as fee']);

        return $i ? ['id' => (int) $i->id, 'number' => $i->invoice_number, 'fee' => $i->fee, 'amount' => (float) $i->amount, 'amountPaid' => (float) $i->amount_paid, 'status' => $i->status] : null;
    }

    /**
     * The fee type a new invoice goes on: the active fee type (tuition: for
     * the session), else a history-only one, as the payments step does.
     * False when there is none and none may be made.
     */
    private function feeTypeFor(string $category, ?string $session, bool $create): object|false|null
    {
        $pinned = config("legacy_migration.fee_types.$category");
        if ($pinned) {
            return DB::table('fee_types')->where('id', $pinned)->first() ?? false;
        }
        $sessionId = $session !== null ? DB::table('academic_sessions')->where('name', $session)->value('id') : null;
        $isCurrent = $category !== 'TUITION' || ($session !== null && $session === $this->currentSession());
        if ($isCurrent) {
            $q = DB::table('fee_types')->where('category', $category)->where('is_active', true);
            $category === 'TUITION' && $q->where(fn ($w) => $w->where('session_id', $sessionId)->orWhereNull('session_id'));
            $real = $q->orderByRaw('session_id IS NULL')->orderByRaw('major_program_id IS NULL')->orderBy('id')->first();
            if ($real !== null) {
                return $real;
            }
            $placeholder = DB::table('fee_types')->where('category', $category)->where('description', FeeTypes::PLACEHOLDER)->orderBy('id')->first();
            if ($placeholder !== null) {
                return $placeholder;
            }
        }
        $sessionName = $sessionId !== null ? $session : null;
        $name = $category === 'TUITION' && ! $isCurrent
            ? 'Tuition Fee (legacy ' . ($sessionName ?? 'unknown session') . ')'
            : ucfirst(strtolower($category)) . ' Fee (legacy' . ($category === 'TUITION' && $sessionName ? " $sessionName" : '') . ', set up later)';
        $existing = DB::table('fee_types')->where('name', $name)->where('category', $category)->first();
        if ($existing !== null || ! $create) {
            return $existing ?? null;
        }
        $id = DB::table('fee_types')->insertGetId([
            'name' => $name,
            'description' => $category === 'TUITION' && ! $isCurrent ? 'Tuition paid on the old ODL portal (Credo). History only; never billed.' : FeeTypes::PLACEHOLDER,
            'amount' => 0, 'category' => $category, 'session_id' => $category === 'TUITION' ? $sessionId : null,
            'major_program_id' => DB::table('major_programs')->where('code', config('legacy_migration.major_program_code'))->value('id'),
            'student_type' => 'ALL', 'is_recurring' => false, 'is_active' => false, 'is_mandatory' => false, 'allow_installments' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('fee_types')->where('id', $id)->first();
    }

    private function currentSession(): ?string
    {
        return $this->cache['current'] ??= (function () {
            try {
                $s = LegacyCurrentSession::resolve(DB::connection('legacy'), config('legacy_migration.current_session'))[0];
                if ($s !== null) {
                    return $s;
                }
            } catch (Throwable) {
                // The old database copy may be unreachable; this portal's active session is used.
            }

            return LegacyValues::session(DB::table('academic_sessions')->where('is_active', true)->orderByDesc('id')->value('name'));
        })();
    }

    private function name(mixed $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $u = DB::table('users')->where('id', $userId)->first(['first_name', 'last_name', 'email']);

        return $u ? (trim($u->first_name . ' ' . $u->last_name) ?: $u->email) : null;
    }

    // ------------------------------------------------------------------- apply

    public function apply(int $uploadId, User $actor): array
    {
        $upload = DB::table('legacy_payment_log_uploads')->where('id', $uploadId)->first();
        abort_if($upload === null, 404, 'Upload not found.');
        abort_if((int) DB::table('legacy_payment_log_uploads')->max('id') !== $uploadId, 409, 'A newer file was uploaded. Apply that one.');
        $rows = json_decode((string) $upload->rows, true) ?: [];
        $byId = collect($rows)->keyBy(fn ($r) => (int) $r['id']);

        $result = DB::transaction(function () use ($rows, $byId, $actor, $uploadId) {
            DB::table('legacy_payment_log_uploads')->where('id', $uploadId)->lockForUpdate()->first();
            $plan = $this->plan($rows);
            $done = [];
            $newInvoices = [];
            foreach ($plan['receipts'] as $r) {
                if (! $r['action']) {
                    continue;
                }
                $row = $byId[$r['legacyIds'][0]];
                $userId = $r['person']['id'];
                if ($r['outcome'] === 'NEW_INVOICE') {
                    $key = "$userId:{$r['category']}:" . ($r['session'] ?? '-');
                    $invoiceId = $newInvoices[$key] ??= $this->makeInvoice($userId, $r, $actor);
                } else {
                    $invoiceId = $r['invoice']['id'];
                }
                $amountBefore = $r['outcome'] === 'NEW_INVOICE' ? null : (float) DB::table('invoices')->where('id', $invoiceId)->value('amount');
                $paymentId = $this->addReceipt($invoiceId, $row, $r);
                $replaced = in_array($r['outcome'], ['REPLACES_ADJUSTMENT', 'ADD_ANYWAY'], true) ? $this->shrinkAdjustments($invoiceId, $r['amount']) : [];
                if ($r['outcome'] === 'ADDS_TO_INVOICE' && $r['category'] !== 'TUITION') {
                    $this->settleAtOldPrice($invoiceId);
                }
                if ($r['outcome'] === 'ADD_ANYWAY') {
                    // Confirmed at Credo as a real payment for this fee: the invoice covers what was paid.
                    $paid = (float) DB::table('payments')->where('invoice_id', $invoiceId)->where('status', 'COMPLETED')->sum('amount');
                    DB::table('invoices')->where('id', $invoiceId)->where('amount', '<', $paid)->update(['amount' => $paid]);
                }
                PaymentCheckService::recompute($invoiceId);
                DB::table('legacy_id_map')->updateOrInsert(
                    ['legacy_table' => 'payment_logs', 'legacy_id' => (string) $row['id'], 'entity' => 'payment'],
                    ['new_table' => 'payments', 'new_id' => $paymentId, 'run_id' => null, 'created_at' => now()],
                );
                $done[(int) $row['id']] = ['invoice_id' => $invoiceId, 'payment_id' => $paymentId, 'user_id' => $userId,
                    'legacy_person_table' => str_starts_with($r['person']['matchedBy'], 'old student account') ? 'users' : 'application_payments'];
                $this->audit->log(['userId' => $actor->id, 'action' => 'APPLY_OLD_PAYMENT_LOG', 'entityType' => 'Payment', 'entityId' => $paymentId,
                    'newValues' => ['reference' => $r['reference'], 'amount' => $r['amount'], 'outcome' => $r['outcome'], 'invoiceId' => $invoiceId, 'replacedAdjustments' => $replaced, 'legacyId' => (int) $row['id'], 'invoiceAmountBefore' => $amountBefore, 'userId' => $userId]]);
            }
            $this->archive($rows, $plan, $done);

            return ['appliedAt' => now()->toIso8601String(), 'applied' => count($done), 'amount' => array_sum(array_map(fn ($r) => $r['action'] ? $r['amount'] : 0, $plan['receipts'])), 'byOutcome' => $plan['summary']['byOutcome']];
        });

        DB::table('legacy_payment_log_uploads')->where('id', $uploadId)->update(['applied_at' => now(), 'applied_by' => $actor->id, 'result' => json_encode($result), 'updated_at' => now()]);

        return $this->current();
    }

    /**
     * Bursary's decision on one receipt (2026-11-19): PERSON (credit this
     * person, found by email or reg number), ADD_ANYWAY (Credo confirms it
     * is a real payment for this fee), or CLEAR.
     */
    public function saveDecision(string $reference, string $action, ?string $person, ?string $note, User $actor): array
    {
        $key = Str::lower(trim($reference));
        abort_if($key === '', 422, 'No reference.');
        if ($action === 'CLEAR') {
            DB::table('legacy_payment_log_decisions')->where('reference_key', $key)->delete();
        } else {
            $userId = null;
            if ($action === 'PERSON') {
                $who = trim((string) $person);
                $userId = DB::table('users')->whereRaw('LOWER(email) = ?', [Str::lower($who)])->value('id')
                    ?? DB::table('students')->whereRaw('LOWER(matric_number) = ?', [Str::lower($who)])->value('user_id')
                    ?? DB::table('users')->whereRaw('LOWER(username) = ?', [Str::lower($who)])->value('id');
                if ($userId === null) {
                    throw ValidationException::withMessages(['person' => "No account here with the email or reg number \"$who\"."]);
                }
            }
            DB::table('legacy_payment_log_decisions')->updateOrInsert(['reference_key' => $key], [
                'action' => $action, 'user_id' => $userId, 'note' => $note !== null ? mb_substr($note, 0, 400) : null,
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'DECIDE_OLD_PAYMENT_LOG', 'entityType' => 'LegacyPaymentLogDecision', 'entityId' => null,
            'newValues' => ['reference' => $reference, 'action' => $action, 'person' => $person, 'note' => $note]]);

        return $this->current();
    }

    /**
     * Every receipt this tool applied that is still recorded (2026-11-25),
     * newest first, with when and by whom, so a mistaken apply can be
     * found and undone. Receipts applied in one go share appliedAt.
     *
     * @return list<array<string, mixed>>
     */
    public function appliedReceipts(): array
    {
        $logs = DB::table('audit_logs')->where('action', 'APPLY_OLD_PAYMENT_LOG')->where('entity_type', 'Payment')
            ->whereIn('entity_id', DB::table('payments')->select('id'))
            ->orderByDesc('id')->get(['id', 'entity_id', 'user_id', 'new_values', 'created_at']);
        $seen = [];
        $out = [];
        foreach ($logs as $log) {
            $paymentId = (int) $log->entity_id;
            if (isset($seen[$paymentId])) {
                continue; // applied, undone and applied again: the latest apply counts
            }
            $seen[$paymentId] = true;
            $v = json_decode((string) $log->new_values, true) ?: [];
            $payment = DB::table('payments')->where('id', $paymentId)->first(['invoice_id', 'amount']);
            $invoice = $payment ? DB::table('invoices')->where('id', $payment->invoice_id)->first(['id', 'invoice_number', 'user_id']) : null;
            $userId = $invoice->user_id ?? ($v['userId'] ?? null);
            $out[] = [
                'paymentId' => $paymentId,
                'reference' => $v['reference'] ?? null,
                'amount' => (float) ($payment->amount ?? ($v['amount'] ?? 0)),
                'outcome' => $v['outcome'] ?? null,
                'person' => $userId !== null ? ['id' => (int) $userId, 'name' => $this->name((int) $userId), 'email' => DB::table('users')->where('id', $userId)->value('email')] : null,
                'invoice' => $invoice ? ['id' => (int) $invoice->id, 'number' => $invoice->invoice_number] : null,
                'replacedOldCredit' => ($v['replacedAdjustments'] ?? []) !== [],
                'appliedAt' => \Illuminate\Support\Carbon::parse($log->created_at)->toIso8601String(),
                'appliedBy' => $this->name($log->user_id !== null ? (int) $log->user_id : null),
            ];
        }

        return $out;
    }

    /**
     * Undo several applied receipts at once (2026-11-25), each exactly as
     * undo() does it. A receipt already undone is skipped.
     *
     * @param  list<int>  $paymentIds
     * @return array{undone: int, skipped: int}
     */
    public function undoMany(array $paymentIds, User $actor): array
    {
        $undone = $skipped = 0;
        foreach (array_values(array_unique($paymentIds)) as $id) {
            if ($this->undoOne((int) $id, $actor, false)) {
                $undone++;
            } else {
                $skipped++;
            }
        }

        return ['undone' => $undone, 'skipped' => $skipped];
    }

    /** Undo one receipt this tool applied: the payment goes, replaced old-portal money comes back, a new invoice it made is removed. */
    public function undo(int $paymentId, User $actor): array
    {
        $this->undoOne($paymentId, $actor, true);

        return $this->current();
    }

    /** @return bool false when $strict is off and there is nothing to undo */
    private function undoOne(int $paymentId, User $actor, bool $strict): bool
    {
        $log = DB::table('audit_logs')->where('action', 'APPLY_OLD_PAYMENT_LOG')->where('entity_type', 'Payment')->where('entity_id', $paymentId)->orderByDesc('id')->first();
        $payment = DB::table('payments')->where('id', $paymentId)->first();
        if (! $strict && ($log === null || $payment === null)) {
            return false;
        }
        abort_if($log === null, 404, 'This payment was not added from the old payment log, so it cannot be undone here.');
        $v = json_decode((string) $log->new_values, true) ?: [];
        abort_if($payment === null, 409, 'Already undone.');

        DB::transaction(function () use ($v, $payment, $paymentId, $actor) {
            $invoiceId = (int) $payment->invoice_id;
            DB::table('legacy_credo_payments')->where('payment_id', $paymentId)->update(['payment_id' => null, 'invoice_id' => null, 'user_id' => null, 'import_status' => 'ARCHIVED', 'updated_at' => now()]);
            DB::table('legacy_id_map')->where('legacy_table', 'payment_logs')->where('entity', 'payment')->where('new_id', $paymentId)->delete();
            DB::table('payments')->where('id', $paymentId)->delete();
            foreach ($v['replacedAdjustments'] ?? [] as $adj) {
                if (DB::table('payments')->where('id', $adj['id'])->exists()) {
                    DB::table('payments')->where('id', $adj['id'])->update(['amount' => $adj['amount'], 'gateway_check_status' => null, 'gateway_check_message' => null, 'updated_at' => now()]);
                } else {
                    DB::table('payments')->insert(['invoice_id' => $invoiceId, 'amount' => $adj['amount'], 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY',
                        'reference_number' => $adj['reference'] ?? ('LEGACY-ADJ-' . $invoiceId . '-r' . $adj['id']), 'status' => 'COMPLETED', 'is_test_mode' => false,
                        'paid_at' => now(), 'verified_at' => now(), 'verified_via' => 'LEGACY_IMPORT', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $left = DB::table('payments')->where('invoice_id', $invoiceId)->exists();
            if (($v['outcome'] ?? null) === 'NEW_INVOICE' && ! $left) {
                DB::table('legacy_id_map')->where('legacy_table', 'invoice_key')->where('entity', 'invoice')->where('new_id', $invoiceId)->delete();
                DB::table('invoices')->where('id', $invoiceId)->delete();
            } else {
                if (isset($v['invoiceAmountBefore']) && $v['invoiceAmountBefore'] !== null) {
                    DB::table('invoices')->where('id', $invoiceId)->update(['amount' => $v['invoiceAmountBefore']]);
                }
                PaymentCheckService::recompute($invoiceId);
            }
            // Not applied again by itself: Bursary chooses the person.
            DB::table('legacy_payment_log_decisions')->updateOrInsert(['reference_key' => Str::lower(trim((string) ($v['reference'] ?? '')))], [
                'action' => 'HOLD', 'user_id' => null, 'note' => 'Undone', 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'UNDO_OLD_PAYMENT_LOG', 'entityType' => 'Payment', 'entityId' => $paymentId, 'oldValues' => (array) $payment, 'newValues' => $v]);
        });

        return true;
    }

    private function makeInvoice(int $userId, array $r, User $actor): int
    {
        $fee = $this->feeTypeFor($r['category'], $r['session'], true);
        abort_if(! is_object($fee), 422, "No {$r['fee']} fee type to credit {$r['reference']} to.");
        $sessionId = $r['session'] !== null ? DB::table('academic_sessions')->where('name', $r['session'])->value('id') : null;
        $isCurrentTuition = $r['category'] === 'TUITION' && (float) $fee->amount > 0 && (bool) $fee->is_active;
        $number = substr(sprintf('LEG-%d-%s-%s', $userId, substr($r['category'], 0, 3), $sessionId ?? 0), 0, 30);
        if (DB::table('invoices')->where('invoice_number', $number)->exists()) {
            $number = substr($number . '-L' . $r['legacyIds'][0], 0, 30);
        }
        $id = DB::table('invoices')->insertGetId([
            'user_id' => $userId,
            'student_id' => DB::table('students')->where('user_id', $userId)->value('id'),
            'session_id' => $fee->session_id ?? null,
            'invoice_number' => $number,
            'fee_type_id' => $fee->id,
            // One-off fees and past tuition: paid in full at the old price. This session's tuition: today's fee.
            'amount' => $isCurrentTuition ? max((float) $fee->amount, $r['amount']) : $r['amount'],
            'amount_paid' => 0,
            'due_date' => LegacyValues::date($r['date']) ?? now(),
            'status' => 'PENDING',
            'issued_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('legacy_id_map')->updateOrInsert(
            ['legacy_table' => 'invoice_key', 'legacy_id' => "$userId:{$r['category']}:" . ($r['session'] ?? '-'), 'entity' => 'invoice'],
            ['new_table' => 'invoices', 'new_id' => $id, 'run_id' => null, 'created_at' => now()],
        );

        return $id;
    }

    /** Several receipts for one new one-off invoice: its amount is what they paid. */
    private function addReceipt(int $invoiceId, array $row, array $r): int
    {
        $reference = trim((string) $row['reference']);
        if ($reference === '' || strlen($reference) > 50 || DB::table('payments')->where('reference_number', $reference)->exists()) {
            $reference = 'LEGACY-CREDO-' . $row['id'];
        }
        $id = DB::table('payments')->insertGetId([
            'invoice_id' => $invoiceId,
            'amount' => $r['amount'],
            'method' => 'GATEWAY',
            'gateway' => 'credo',
            'reference_number' => $reference,
            'gateway_transaction_id' => mb_substr((string) $row['reference'], 0, 100),
            'status' => 'COMPLETED',
            'paid_at' => LegacyValues::date($row['created_at'] ?? null) ?? now(),
            'verified_at' => now(),
            'verified_via' => 'LEGACY_IMPORT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($r['outcome'] === 'NEW_INVOICE') {
            $inv = DB::table('invoices')->where('id', $invoiceId)->first(['amount', 'fee_type_id']);
            $paid = (float) DB::table('payments')->where('invoice_id', $invoiceId)->where('status', 'COMPLETED')->sum('amount');
            $fee = DB::table('fee_types')->where('id', $inv->fee_type_id)->first(['amount', 'is_active']);
            $isCurrentTuition = $r['category'] === 'TUITION' && (float) $fee->amount > 0 && (bool) $fee->is_active;
            if (! $isCurrentTuition && $paid > (float) $inv->amount) {
                DB::table('invoices')->where('id', $invoiceId)->update(['amount' => $paid]);
            }
        }

        return $id;
    }

    /** @return list<array{id: int, amount: float, left: float}> the old-portal adjustments reduced by $amount */
    private function shrinkAdjustments(int $invoiceId, float $amount): array
    {
        $changed = [];
        $left = $amount;
        foreach (DB::table('payments')->where('invoice_id', $invoiceId)->where('gateway', 'LEGACY')->where('status', 'COMPLETED')->orderBy('id')->get(['id', 'amount', 'reference_number']) as $adj) {
            if ($left <= 0.005) {
                break;
            }
            $take = min($left, (float) $adj->amount);
            $remaining = round((float) $adj->amount - $take, 2);
            if ($remaining <= 0.005) {
                DB::table('payments')->where('id', $adj->id)->delete();
            } else {
                DB::table('payments')->where('id', $adj->id)->update(['amount' => $remaining, 'gateway_check_status' => null, 'gateway_check_message' => null, 'updated_at' => now()]);
            }
            $changed[] = ['id' => (int) $adj->id, 'reference' => $adj->reference_number, 'amount' => (float) $adj->amount, 'left' => max(0, $remaining)];
            $left -= $take;
        }

        return $changed;
    }

    /** A one-off fee opened here and unpaid, paid on the old portal at the old price: settled at that price. */
    private function settleAtOldPrice(int $invoiceId): void
    {
        $inv = DB::table('invoices')->where('id', $invoiceId)->first(['amount']);
        $paid = (float) DB::table('payments')->where('invoice_id', $invoiceId)->where('status', 'COMPLETED')->sum('amount');
        $hasOnlyOldReceipts = ! DB::table('payments')->where('invoice_id', $invoiceId)->where('status', 'COMPLETED')->where(fn ($w) => $w->whereNull('verified_via')->orWhere('verified_via', '!=', 'LEGACY_IMPORT'))->exists();
        if ($hasOnlyOldReceipts && $paid > 0 && $paid < (float) $inv->amount) {
            DB::table('invoices')->where('id', $invoiceId)->update(['amount' => $paid]);
        }
    }

    /** Every row of the file in the permanent Credo archive, with what happened to it. */
    private function archive(array $rows, array $plan, array $done): void
    {
        $types = config('legacy_migration.payment_types');
        $status = [];
        foreach ($plan['receipts'] as $r) {
            foreach ($r['legacyIds'] as $id) {
                $status[$id] = match ($r['outcome']) {
                    'RECORDED' => 'IMPORTED',
                    'NO_PERSON', 'SHARED_REFERENCE', 'AMBIGUOUS_PERSON' => 'NO_PERSON',
                    'UNKNOWN_FEE' => 'UNKNOWN_TYPE',
                    'NO_FEE_TYPE' => 'NO_FEE_TYPE',
                    default => 'ARCHIVED',
                };
            }
        }
        foreach ($plan['ignored'] as $i) {
            $status[$i['legacyId']] = str_contains($i['reason'], 'counted once') ? 'DUPLICATE' : 'NOT_PAID';
        }
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $existing = DB::table('legacy_credo_payments')->where('source_table', 'payment_logs')->where('legacy_id', $id)->first(['id', 'payment_id', 'import_status']);
            $values = [
                'legacy_user_id' => (int) $row['user_id'],
                'payment_type' => (string) $row['payment_type'],
                'fee_category' => $types[Str::lower(trim((string) $row['payment_type']))] ?? null,
                'amount' => (float) $row['amount'],
                'reference' => (string) $row['reference'],
                'status' => (string) $row['status'],
                'mode' => ($row['mode'] ?? '') === '' ? null : $row['mode'],
                'academic_session' => $row['academic_session'] ?? null,
                'academic_semester' => $row['academic_semester'] ?? null,
                'legacy_created_at' => $row['created_at'] ?? null,
                'legacy_updated_at' => $row['updated_at'] ?? null,
                'legacy_deleted_at' => $row['deleted_at'] ?? null,
                'updated_at' => now(),
            ];
            if (isset($done[$id])) {
                $values += ['import_status' => 'IMPORTED'] + $done[$id];
            } elseif ($existing === null || $existing->payment_id === null) {
                $values['import_status'] = $status[$id] ?? 'ARCHIVED';
            }
            if ($existing === null) {
                DB::table('legacy_credo_payments')->insert($values + ['source_table' => 'payment_logs', 'legacy_id' => $id, 'created_at' => now()]);
            } else {
                DB::table('legacy_credo_payments')->where('id', $existing->id)->update($values);
            }
        }
    }
}
