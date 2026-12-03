<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\Payment;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unassigned payments (2026-12-03): Credo receipts no portal account matches
 * yet, kept on record and flagged as belonging to no one, then assigned to
 * a person once it is known whose they are.
 */
class UnassignedPaymentService
{
    public function __construct(
        private readonly CredoExportAuditService $credo,
        private readonly AuditService $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $status): array
    {
        return DB::table('unassigned_payments')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status = 'UNASSIGNED' THEN 0 ELSE 1 END")
            ->orderByDesc('paid_at')
            ->get()
            ->map(fn ($r) => $this->row($r))
            ->all();
    }

    /**
     * Record the current Credo export's payments with no portal user as
     * unassigned. $transRefs limits it to those; already recorded ones (here
     * or as payments) are skipped.
     *
     * @param  list<string>|null  $transRefs
     * @return array{recorded: int, skipped: list<string>}
     */
    public function holdFromCredoExport(?array $transRefs, User $actor): array
    {
        $wanted = $transRefs !== null ? array_map(fn ($r) => Str::lower(trim($r)), $transRefs) : null;
        $recorded = 0;
        $skipped = [];

        foreach ($this->credo->noPersonRows() as $row) {
            $ref = (string) ($row['transRef'] ?: $row['paymentRef']);
            if ($wanted !== null && ! in_array(Str::lower($ref), $wanted, true)) {
                continue;
            }
            $refs = array_filter([$row['transRef'], $row['paymentRef']]);
            if (DB::table('unassigned_payments')->where('transaction_ref', $ref)->exists()
                || Payment::query()->whereIn('reference_number', $refs)->orWhereIn('gateway_transaction_id', $refs)->exists()) {
                $skipped[] = "$ref: already on record.";

                continue;
            }
            $id = DB::table('unassigned_payments')->insertGetId([
                'gateway' => 'credo',
                'transaction_ref' => $ref,
                'payment_ref' => $row['paymentRef'] ?: null,
                'amount' => $row['settled'],
                'debited_amount' => $row['debited'],
                'paid_at' => $row['date'] ? Carbon::parse($row['date']) : null,
                'method' => $row['method'] ?: null,
                'service_code' => $row['serviceCode'] ?: null,
                'payer_name' => $row['name'] ? trim(preg_replace('/\s+/', ' ', $row['name'])) : null,
                'payer_email' => $row['email'] ?: null,
                'payer_phone' => $row['phone'] ?: null,
                'source' => 'CREDO_EXPORT',
                'status' => 'UNASSIGNED',
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'UnassignedPayment', 'entityId' => $id,
                'newValues' => ['transRef' => $ref, 'amount' => $row['settled'], 'paidAt' => $row['date'], 'payer' => $row['name']]]);
            $recorded++;
        }

        return ['recorded' => $recorded, 'skipped' => $skipped];
    }

    /** Who it would go to, and the invoices or fee types it could go on. */
    public function options(int $id, int $userId): array
    {
        $r = $this->find($id);
        $user = $this->user($userId);

        return [
            'payment' => $this->row($r),
            'person' => $this->person($user),
        ] + $this->credo->optionsFor($user->id, (float) $r->amount);
    }

    /** @param array{userId: int, invoiceId?: ?int, feeTypeId?: ?int, sessionId?: ?int, note?: ?string} $data */
    public function assign(int $id, array $data, User $actor): array
    {
        $r = $this->find($id);
        abort_if($r->status !== 'UNASSIGNED', Response::HTTP_UNPROCESSABLE_ENTITY, 'This payment has already been assigned.');
        $user = $this->user((int) $data['userId']);
        $options = $this->credo->optionsFor($user->id, (float) $r->amount);

        $invoice = null;
        $feeTypeId = (int) ($data['feeTypeId'] ?? 0);
        if (! empty($data['invoiceId'])) {
            abort_unless(collect($options['invoices'])->contains('id', (int) $data['invoiceId']), Response::HTTP_UNPROCESSABLE_ENTITY, 'That invoice is not this person\'s.');
            $invoice = DB::table('invoices')->where('id', (int) $data['invoiceId'])->first(['id', 'user_id', 'invoice_number']);
        } else {
            abort_unless($feeTypeId > 0 && collect($options['feeTypes'])->contains('id', $feeTypeId), Response::HTTP_UNPROCESSABLE_ENTITY, 'Choose one of this person\'s invoices or a fee type.');
        }
        $refs = array_filter([$r->transaction_ref, $r->payment_ref]);
        abort_if(Payment::query()->whereIn('reference_number', $refs)->orWhereIn('gateway_transaction_id', $refs)->exists(), Response::HTTP_CONFLICT, 'A payment with this reference is already recorded.');

        $paymentId = DB::transaction(function () use ($r, $user, $invoice, $feeTypeId, $data, $actor) {
            $who = trim($user->first_name.' '.$user->last_name);
            $payment = $this->credo->recordReceipt([
                'settled' => (float) $r->amount,
                'method' => $r->method,
                'paymentRef' => $r->payment_ref,
                'transRef' => $r->transaction_ref,
                'serviceCode' => $r->service_code,
                'date' => $r->paid_at !== null ? Carbon::parse($r->paid_at)->toIso8601String() : null,
            ], $user->id, $invoice, $feeTypeId, (int) ($data['sessionId'] ?? 0) ?: null, $actor, 'UNASSIGNED_PAYMENT', "Held as unassigned (paid by {$r->payer_name}), then assigned to $who.");
            DB::table('unassigned_payments')->where('id', $r->id)->update([
                'status' => 'ASSIGNED', 'assigned_user_id' => $user->id, 'assigned_payment_id' => $payment->id,
                'assigned_by' => $actor->id, 'assigned_at' => now(),
                'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim($data['note']) : $r->note,
                'updated_at' => now(),
            ]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'UnassignedPayment', 'entityId' => $r->id,
                'oldValues' => ['status' => 'UNASSIGNED'], 'newValues' => ['status' => 'ASSIGNED', 'userId' => $user->id, 'paymentId' => $payment->id, 'note' => $data['note'] ?? null]]);

            return $payment->id;
        });

        return $this->row($this->find($id)) + ['paymentId' => $paymentId];
    }

    // ---------------------------------------------------------------- helpers

    private function find(int $id): object
    {
        $r = DB::table('unassigned_payments')->where('id', $id)->first();
        abort_if($r === null, Response::HTTP_NOT_FOUND, 'Unassigned payment not found.');

        return $r;
    }

    private function user(int $userId): User
    {
        $user = User::query()->whereNull('deleted_at')->find($userId);
        abort_if($user === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'That account does not exist or was deleted.');

        return $user;
    }

    /** @return array<string, mixed> */
    private function person(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => trim($u->first_name.' '.$u->last_name),
            'email' => $u->email,
            'matricNumber' => DB::table('students')->where('user_id', $u->id)->value('matric_number'),
        ];
    }

    /** @return array<string, mixed> */
    private function row(object $r): array
    {
        $assigned = $r->assigned_user_id !== null ? User::query()->find($r->assigned_user_id) : null;
        $by = $r->assigned_by !== null ? User::query()->find($r->assigned_by) : null;

        return [
            'id' => (int) $r->id,
            'gateway' => $r->gateway,
            'transactionRef' => $r->transaction_ref,
            'paymentRef' => $r->payment_ref,
            'amount' => number_format((float) $r->amount, 2, '.', ''),
            'debitedAmount' => $r->debited_amount !== null ? number_format((float) $r->debited_amount, 2, '.', '') : null,
            'paidAt' => $r->paid_at !== null ? Carbon::parse($r->paid_at)->toIso8601String() : null,
            'method' => $r->method,
            'payerName' => $r->payer_name,
            'payerEmail' => $r->payer_email,
            'payerPhone' => $r->payer_phone,
            'source' => $r->source,
            'note' => $r->note,
            'status' => $r->status,
            'assignedTo' => $assigned !== null ? $this->person($assigned) : null,
            'assignedPaymentId' => $r->assigned_payment_id !== null ? (int) $r->assigned_payment_id : null,
            'assignedBy' => $by !== null ? trim($by->first_name.' '.$by->last_name) : null,
            'assignedAt' => $r->assigned_at !== null ? Carbon::parse($r->assigned_at)->toIso8601String() : null,
        ];
    }
}
