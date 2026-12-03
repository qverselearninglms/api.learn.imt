<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\Payment\FeeType;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The old portal's Credo payments, one by one (2026-11-29): who paid (from the
 * archived copy of the old portal's person record), what for, what happened
 * to it here, and to whom it was credited. A payment that wasn't brought
 * across (no matching person, ...) can be credited to a portal account by
 * hand: an invoice of the chosen fee type and session (made if missing) gets
 * a COMPLETED Credo payment with the original reference, exactly as the
 * migration records one.
 */
class CredoArchiveService
{
    public const STATUS_LABELS = [
        'IMPORTED' => 'Recorded as paid',
        'NO_PERSON' => 'No matching person',
        'DUPLICATE' => 'Same Credo reference logged twice (counted once)',
        'NOT_PAID' => 'Not a successful payment',
        'UNKNOWN_TYPE' => 'Unknown payment type',
        'NO_FEE_TYPE' => 'No fee type to record it against',
        'ARCHIVED' => 'Kept for reference only',
        'REMOVED_DUPLICATE' => 'Repeat removed (the original is counted)',
    ];

    public function __construct(private readonly AuditService $audit) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function list(array $f): array
    {
        $q = DB::table('legacy_credo_payments as c')
            ->leftJoin('legacy_archive_rows as a', function ($j) {
                $j->on('a.legacy_id', '=', DB::raw('CAST(c.legacy_user_id AS CHAR)'))->where('a.legacy_table', '=', 'application_payments');
            })
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('invoices as i', 'i.id', '=', 'c.invoice_id')
            ->leftJoin('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->when(! empty($f['importStatus']), fn ($q) => $q->where('c.import_status', $f['importStatus']), fn ($q) => $q->where('c.import_status', '!=', 'REMOVED_DUPLICATE'))
            ->when(! empty($f['category']), fn ($q) => $f['category'] === 'NONE' ? $q->whereNull('c.fee_category') : $q->where('c.fee_category', $f['category']))
            ->when(trim((string) ($f['search'] ?? '')) !== '', function ($q) use ($f) {
                $t = '%'.trim((string) $f['search']).'%';
                $q->where(fn ($w) => $w->where('c.reference', 'like', $t)->orWhere('c.legacy_email', 'like', $t)->orWhere('c.legacy_reg_number', 'like', $t)
                    ->orWhere('a.data', 'like', $t)->orWhere('u.email', 'like', $t)->orWhere('u.first_name', 'like', $t)->orWhere('u.last_name', 'like', $t));
            })
            ->orderByDesc('c.legacy_created_at')->orderByDesc('c.id');

        $perPage = max(1, min(200, (int) ($f['perPage'] ?? 50)));
        $page = $q->paginate($perPage, ['c.*', 'a.data as person', 'u.first_name as u_first', 'u.last_name as u_last', 'u.email as u_email',
            'i.invoice_number', 'i.status as invoice_status', 'f.name as fee_type'], 'page', max(1, (int) ($f['page'] ?? 1)));

        $data = collect($page->items())->map(function ($r) {
            $p = $r->person !== null ? (json_decode((string) $r->person, true) ?: []) : [];
            $name = trim(implode(' ', array_filter([$p['first_name'] ?? null, $p['other_name'] ?? null, $p['last_name'] ?? null])));

            return [
                'id' => (int) $r->id,
                'source' => $r->source_table,
                'legacyId' => (int) $r->legacy_id,
                'reference' => $r->reference,
                'amount' => (float) $r->amount,
                'credoStatus' => $r->status,
                'paymentType' => $r->payment_type,
                'category' => $r->fee_category,
                'session' => $r->academic_session,
                'semester' => $r->academic_semester,
                'paidAt' => $r->legacy_created_at,
                'importStatus' => $r->import_status,
                'importStatusLabel' => self::STATUS_LABELS[$r->import_status] ?? $r->import_status,
                'payer' => [
                    'name' => $name !== '' ? $name : null,
                    'email' => $p['email'] ?? $r->legacy_email,
                    'phone' => $p['phone_number'] ?? null,
                    'regNumber' => $p['reg_number'] ?? $p['matric_number'] ?? $r->legacy_reg_number,
                    'oldPersonId' => $r->legacy_user_id !== null ? (int) $r->legacy_user_id : null,
                    'oldProgram' => $p['program'] ?? null,
                    'oldSession' => $p['academic_session'] ?? null,
                ],
                'creditedTo' => $r->user_id !== null ? ['userId' => (int) $r->user_id, 'name' => trim(($r->u_first ?? '').' '.($r->u_last ?? '')), 'email' => $r->u_email] : null,
                'invoice' => $r->invoice_id !== null ? ['id' => (int) $r->invoice_id, 'number' => $r->invoice_number, 'feeType' => $r->fee_type, 'status' => $r->invoice_status] : null,
                'canCredit' => $r->payment_id === null && in_array($r->import_status, ['NO_PERSON', 'NO_FEE_TYPE', 'UNKNOWN_TYPE', 'ARCHIVED'], true),
            ];
        })->all();

        return ['data' => $data, 'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'perPage' => $page->perPage(), 'total' => $page->total()]];
    }

    /** Query reference (2026-11-29): Credo, the person, the fee and the session (CredoReferenceQuery). */
    public function query(int $archiveId): array
    {
        $row = DB::table('legacy_credo_payments')->where('id', $archiveId)->first();
        abort_if($row === null, Response::HTTP_NOT_FOUND, 'Payment not found.');

        return ['archiveId' => (int) $row->id, 'reference' => $row->reference, 'importStatus' => $row->import_status] + app(CredoReferenceQuery::class)->run($row);
    }

    /**
     * Repeats of a Credo reference the old portal logged more than once
     * (2026-11-29). The original is already counted, so the repeats are taken
     * off the list and the totals. They stay in the archive (marked), so a
     * later run of the Payments step doesn't bring them back.
     *
     * @return array{removed: int}
     */
    public function removeDuplicates(User $actor): array
    {
        $ids = DB::table('legacy_credo_payments')->where('import_status', 'DUPLICATE')->pluck('id');
        $removed = $ids->isEmpty() ? 0 : DB::table('legacy_credo_payments')->whereIn('id', $ids)->update(['import_status' => 'REMOVED_DUPLICATE', 'updated_at' => now()]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'REMOVE_DUPLICATE_LEGACY_PAYMENTS', 'entityType' => 'LegacyCredoPayment', 'entityId' => 0,
            'newValues' => ['removed' => $removed, 'ids' => $ids->take(500)->all()]]);

        return ['removed' => $removed];
    }

    /** A portal account by email, for crediting. */
    public function person(string $email): ?array
    {
        $u = User::query()->with(['student.program', 'student.currentLevel'])->where('email', trim($email))->first();

        return $u === null ? null : [
            'userId' => $u->id,
            'name' => trim($u->first_name.' '.$u->last_name),
            'email' => $u->email,
            'student' => $u->student !== null ? ['matricNumber' => $u->student->matric_number, 'program' => $u->student->program?->name, 'level' => $u->student->currentLevel?->name] : null,
            'oldPortalRows' => $this->oldRows($u),
            'payments' => $this->accountPayments($u),
        ];
    }

    /**
     * Old-portal person rows linked to this account (2026-11-29): which
     * users / application_payments rows the import treated as this person,
     * with the old row's own name, email and reg number, and the Credo
     * payments credited through it. A wrong link can be removed (unlink).
     *
     * @return list<array<string, mixed>>
     */
    public function oldRows(User $u): array
    {
        $studentId = $u->student?->id;
        $links = DB::table('legacy_id_map')->whereIn('legacy_table', ['users', 'application_payments'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('new_table', 'users')->where('new_id', $u->id))
                ->when($studentId !== null, fn ($q) => $q->orWhere(fn ($w) => $w->where('new_table', 'students')->where('new_id', $studentId))))
            ->whereIn('entity', ['user', 'student', 'applicant'])
            ->get(['legacy_table', 'legacy_id', 'entity'])->groupBy(fn ($r) => $r->legacy_table.'|'.$r->legacy_id);

        $out = [];
        foreach ($links as $key => $rows) {
            [$table, $id] = explode('|', $key, 2);
            $data = json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', $table)->where('legacy_id', $id)->value('data'), true) ?: [];
            $paid = DB::table('legacy_credo_payments')->where('user_id', $u->id)->where('legacy_person_table', $table)->where('legacy_user_id', $id);
            $out[] = [
                'legacyTable' => $table, 'legacyId' => $id, 'links' => $rows->pluck('entity')->values()->all(),
                'name' => trim(($data['first_name'] ?? '').' '.($data['other_name'] ?? '').' '.($data['last_name'] ?? '')) ?: null,
                'email' => $data['email'] ?? null, 'regNumber' => $data['reg_number'] ?? null,
                'admissionStatus' => $data['admission_status'] ?? null, 'createdAt' => $data['created_at'] ?? null,
                'emailMatches' => isset($data['email']) && strcasecmp(trim((string) $data['email']), (string) $u->email) === 0,
                'creditedPayments' => (clone $paid)->count(), 'creditedAmount' => (float) (clone $paid)->sum('amount'),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> what the account has paid, and the old Credo payments credited to it */
    private function accountPayments(User $u): array
    {
        $credo = DB::table('legacy_credo_payments')->where('user_id', $u->id)->orderBy('legacy_created_at')
            ->get(['id', 'reference', 'amount', 'payment_type', 'legacy_email', 'legacy_reg_number', 'legacy_person_table', 'legacy_user_id', 'import_status', 'legacy_created_at']);

        return [
            'invoicesPaid' => (float) DB::table('invoices')->where('user_id', $u->id)->where('status', '!=', 'CANCELLED')->sum('amount_paid'),
            'credo' => $credo->map(fn ($c) => [
                'archiveId' => (int) $c->id, 'reference' => $c->reference, 'amount' => (float) $c->amount, 'paymentType' => $c->payment_type,
                'payerEmail' => $c->legacy_email, 'regNumber' => $c->legacy_reg_number, 'importStatus' => $c->import_status, 'date' => $c->legacy_created_at,
                'oldRow' => $c->legacy_person_table !== null ? $c->legacy_person_table.' #'.$c->legacy_user_id : null,
            ])->all(),
        ];
    }

    /**
     * Remove a wrong link between an old-portal row and this account
     * (2026-11-29), e.g. a test row that shared a reg number with a real
     * student. Nothing imported is deleted: payments already credited
     * through it stay and are listed so they can be checked.
     *
     * @return array<string, mixed>
     */
    public function unlink(int $userId, string $legacyTable, string $legacyId, User $actor): array
    {
        $u = User::query()->with('student')->findOrFail($userId);
        $studentId = $u->student?->id;
        $q = DB::table('legacy_id_map')->where('legacy_table', $legacyTable)->where('legacy_id', $legacyId)->whereIn('entity', ['user', 'student', 'applicant'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('new_table', 'users')->where('new_id', $u->id))
                ->when($studentId !== null, fn ($q) => $q->orWhere(fn ($w) => $w->where('new_table', 'students')->where('new_id', $studentId))));
        $rows = (clone $q)->get(['id', 'entity']);
        abort_if($rows->isEmpty(), Response::HTTP_NOT_FOUND, "Old $legacyTable #$legacyId is not linked to this account.");
        DB::table('legacy_id_map')->whereIn('id', $rows->pluck('id'))->delete();
        // Never recorded as paid (only tagged to this person): untagged.
        $untagged = DB::table('legacy_credo_payments')->where('user_id', $u->id)->where('legacy_person_table', $legacyTable)->where('legacy_user_id', $legacyId)
            ->whereNull('payment_id')->update(['user_id' => null, 'import_status' => 'NO_PERSON', 'updated_at' => now()]);
        $paid = DB::table('legacy_credo_payments')->where('user_id', $u->id)->where('legacy_person_table', $legacyTable)->where('legacy_user_id', $legacyId)->count();
        $this->audit->log(['userId' => $actor->id, 'action' => 'UNLINK_LEGACY_ROW', 'entityType' => 'User', 'entityId' => $u->id,
            'oldValues' => ['legacyTable' => $legacyTable, 'legacyId' => $legacyId, 'links' => $rows->pluck('entity')->all()], 'newValues' => ['creditedPaymentsKept' => $paid]]);

        return ['removed' => $rows->count(), 'creditedPaymentsKept' => $paid, 'untagged' => $untagged];
    }

    /** @return array<string, mixed> */
    public function credit(int $archiveId, int $userId, int $feeTypeId, ?int $sessionId, User $actor): array
    {
        return DB::transaction(function () use ($archiveId, $userId, $feeTypeId, $sessionId, $actor) {
            $row = DB::table('legacy_credo_payments')->where('id', $archiveId)->lockForUpdate()->first();
            abort_if($row === null, Response::HTTP_NOT_FOUND, 'Payment not found.');
            abort_if($row->payment_id !== null || $row->import_status === 'IMPORTED', Response::HTTP_CONFLICT, 'This payment is already recorded as paid.');
            abort_if($row->import_status === 'NOT_PAID', Response::HTTP_CONFLICT, "Credo did not mark this payment successful ({$row->status}); it can't be credited.");
            abort_if($row->import_status === 'DUPLICATE', Response::HTTP_CONFLICT, 'This is a repeat of a Credo reference that was already counted once.');
            $ref = trim((string) $row->reference);
            abort_if($ref !== '' && DB::table('payments')->where('reference_number', $ref)->orWhere('gateway_transaction_id', $ref)->exists(),
                Response::HTTP_CONFLICT, "A payment with Credo reference $ref is already recorded.");

            $user = User::query()->with('student')->findOrFail($userId);
            $fee = FeeType::query()->findOrFail($feeTypeId);
            $sessionId ??= $fee->session_id;

            $invoice = DB::table('invoices')->where('user_id', $user->id)->where('fee_type_id', $fee->id)
                ->where(fn ($q) => $sessionId === null ? $q->whereNull('session_id') : $q->where('session_id', $sessionId))->lockForUpdate()->first();
            if ($invoice === null) {
                $id = DB::table('invoices')->insertGetId([
                    'user_id' => $user->id, 'student_id' => $user->student?->id, 'session_id' => $sessionId,
                    'invoice_number' => substr(sprintf('LEG-%d-%s-C%d', $user->id, substr((string) $fee->category, 0, 3), $row->id), 0, 30),
                    'fee_type_id' => $fee->id, 'amount' => (float) $fee->amount > 0 ? (float) $fee->amount : (float) $row->amount, 'amount_paid' => 0,
                    'due_date' => $row->legacy_created_at ?? now(), 'status' => 'PENDING', 'issued_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $invoice = DB::table('invoices')->where('id', $id)->first();
            }

            $paymentId = DB::table('payments')->insertGetId([
                'invoice_id' => $invoice->id, 'amount' => (float) $row->amount, 'method' => 'GATEWAY', 'gateway' => 'credo',
                'reference_number' => $ref !== '' && strlen($ref) <= 50 ? $ref : 'LEGACY-CREDO-'.$row->id,
                'gateway_transaction_id' => mb_substr($ref, 0, 100), 'status' => 'COMPLETED',
                'paid_at' => $row->legacy_created_at ?? now(), 'verified_at' => now(), 'verified_via' => 'LEGACY_IMPORT',
                'session_id' => $sessionId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $paid = round((float) $invoice->amount_paid + (float) $row->amount, 2);
            $status = $paid + 0.005 >= (float) $invoice->amount ? 'PAID' : 'PARTIALLY_PAID';
            DB::table('invoices')->where('id', $invoice->id)->update(['amount_paid' => $paid, 'status' => $status, 'updated_at' => now()]);
            DB::table('legacy_credo_payments')->where('id', $row->id)->update(['user_id' => $user->id, 'invoice_id' => $invoice->id, 'payment_id' => $paymentId,
                'import_status' => 'IMPORTED', 'updated_at' => now()]);

            $this->audit->log(['userId' => $actor->id, 'action' => 'CREDIT_LEGACY_PAYMENT', 'entityType' => 'Payment', 'entityId' => $paymentId,
                'oldValues' => ['importStatus' => $row->import_status], 'newValues' => ['archiveId' => $row->id, 'reference' => $ref, 'amount' => (float) $row->amount,
                    'userId' => $user->id, 'feeTypeId' => $fee->id, 'sessionId' => $sessionId, 'invoiceId' => $invoice->id]]);

            return ['paymentId' => $paymentId, 'invoiceId' => (int) $invoice->id, 'invoiceStatus' => $status, 'amountPaid' => $paid];
        });
    }
}
