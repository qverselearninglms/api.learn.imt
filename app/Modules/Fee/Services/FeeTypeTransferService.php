<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\FeeType;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Move a fee type's records to another fee type (2026-11-28), e.g. a fee
 * type created by mistake that already has invoices and payments, so it can
 * then be deleted (a fee type with invoices can't be).
 *
 *  - Each invoice moves to the other fee type, with its payments.
 *  - Where the person already has an invoice of the other fee type for the
 *    same session, the two are merged: the payments move onto that invoice,
 *    what was paid is added up and its status recalculated, and the moved
 *    invoice is removed.
 *  - Admission payment steps pointing at the fee type point at the other one.
 *  - Its payment split rules move (or are dropped where the other already has one).
 *  - Optionally, the fee type is then deleted.
 */
class FeeTypeTransferService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return array<string, mixed> */
    public function preview(FeeType $from, FeeType $to): array
    {
        $this->assertPair($from, $to);
        $invoices = DB::table('invoices')->where('fee_type_id', $from->id);

        return [
            'from' => $this->describe($from),
            'to' => $this->describe($to),
            'sameCategory' => $from->category === $to->category,
            'invoices' => (clone $invoices)->count(),
            'paidInvoices' => (clone $invoices)->where('amount_paid', '>', 0)->count(),
            'amountPaid' => (float) (clone $invoices)->sum('amount_paid'),
            'payments' => DB::table('payments')->whereIn('invoice_id', (clone $invoices)->select('id'))->count(),
            'merges' => $this->conflicts($from, $to)->count(),
            'admissionSteps' => $this->stepsUsing($from)->count(),
            'splitRules' => DB::table('split_rules')->where('fee_type_id', $from->id)->count(),
        ];
    }

    /** @return array<string, int|bool> */
    public function apply(FeeType $from, FeeType $to, bool $deleteAfter, User $actor): array
    {
        $this->assertPair($from, $to);
        $out = ['moved' => 0, 'merged' => 0, 'paymentsMoved' => 0, 'admissionSteps' => 0, 'splitRules' => 0, 'deleted' => false];

        DB::transaction(function () use ($from, $to, $deleteAfter, &$out) {
            $conflicts = $this->conflicts($from, $to)->get(['a.id as from_id', 'b.id as to_id'])->keyBy('from_id');

            foreach (DB::table('invoices')->where('fee_type_id', $from->id)->lockForUpdate()->get() as $inv) {
                $into = $conflicts->get($inv->id)?->to_id;
                if ($into === null) {
                    DB::table('invoices')->where('id', $inv->id)->update(['fee_type_id' => $to->id, 'updated_at' => now()]);
                    $out['moved']++;

                    continue;
                }
                // Merge into the person's invoice of the other fee type for the same session.
                $target = DB::table('invoices')->where('id', $into)->lockForUpdate()->first();
                $hasPending = DB::table('payments')->where('invoice_id', $into)->where('status', 'PENDING')->exists();
                if ($hasPending) {
                    DB::table('payments')->where('invoice_id', $inv->id)->where('status', 'PENDING')
                        ->update(['status' => 'SUPERSEDED', 'review_reason' => 'MERGED_FEE_TYPE']);
                }
                $out['paymentsMoved'] += DB::table('payments')->where('invoice_id', $inv->id)->update(['invoice_id' => $into]);
                DB::table('legacy_credo_payments')->where('invoice_id', $inv->id)->update(['invoice_id' => $into]);
                $paid = round((float) $target->amount_paid + (float) $inv->amount_paid, 2);
                $status = match (true) {
                    $paid + 0.005 >= (float) $target->amount => 'PAID',
                    $paid > 0 => 'PARTIALLY_PAID',
                    default => $target->status,
                };
                DB::table('invoices')->where('id', $into)->update(['amount_paid' => $paid, 'status' => $status, 'updated_at' => now()]);
                DB::table('invoices')->where('id', $inv->id)->delete();
                $out['merged']++;
            }

            foreach ($this->stepsUsing($from)->get(['id', 'config']) as $step) {
                $config = json_decode((string) $step->config, true) ?: [];
                $config['feeTypeId'] = $to->id;
                DB::table('admission_step_definitions')->where('id', $step->id)->update(['config' => json_encode($config), 'updated_at' => now()]);
                $out['admissionSteps']++;
            }

            foreach (DB::table('split_rules')->where('fee_type_id', $from->id)->get(['id', 'major_program_id']) as $rule) {
                $taken = DB::table('split_rules')->where('fee_type_id', $to->id)->where('major_program_id', $rule->major_program_id)->exists();
                $taken
                    ? DB::table('split_rules')->where('id', $rule->id)->delete()
                    : DB::table('split_rules')->where('id', $rule->id)->update(['fee_type_id' => $to->id]);
                $out['splitRules']++;
            }

            if ($deleteAfter) {
                DB::table('fee_types')->where('id', $from->id)->delete();
                $out['deleted'] = true;
            }
        });

        $this->audit->log(['userId' => $actor->id, 'action' => 'TRANSFER_FEE_TYPE', 'entityType' => 'FeeType', 'entityId' => $from->id,
            'oldValues' => $from->only(['name', 'category', 'amount']), 'newValues' => $out + ['toFeeTypeId' => $to->id, 'toName' => $to->name]]);

        return $out;
    }

    private function assertPair(FeeType $from, FeeType $to): void
    {
        abort_if($from->id === $to->id, Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick a different fee type to move the records to.');
    }

    /** Invoices of $from whose person already has a $to invoice for the same session. */
    private function conflicts(FeeType $from, FeeType $to)
    {
        return DB::table('invoices as a')->join('invoices as b', function ($j) use ($to) {
            $j->on('b.user_id', '=', 'a.user_id')->where('b.fee_type_id', $to->id)
                ->whereRaw('coalesce(b.session_id, 0) = coalesce(a.session_id, 0)');
        })->where('a.fee_type_id', $from->id);
    }

    private function stepsUsing(FeeType $from)
    {
        // config may be a JSON column (MySQL writes {"feeTypeId": 12}) or text; JSON_EXTRACT reads both.
        return DB::table('admission_step_definitions')->whereNotNull('config')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(config, '$.feeTypeId')) = ?", [(string) $from->id]);
    }

    private function describe(FeeType $f): array
    {
        return ['id' => $f->id, 'name' => $f->name, 'category' => $f->category, 'amount' => (float) $f->amount, 'isActive' => (bool) $f->is_active];
    }
}
