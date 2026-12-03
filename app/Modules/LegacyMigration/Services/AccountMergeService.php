<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Merge a second account of the same person into their main one
 * (2026-11-29), e.g. an earlier application under another email. Its
 * invoices and payments move to the main account as history (they are
 * records of what was paid, not credit toward the main account's fees), as
 * do the old Credo payments recorded on it. The second account is then
 * deleted (login removed, records kept). Its old-portal links are left on
 * it, so old payments of that earlier application are never credited to
 * the main account by a later import or repair.
 */
class AccountMergeService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return array<string, mixed> */
    public function merge(int $fromUserId, int $intoUserId, User $actor, Request $request): array
    {
        abort_if($fromUserId === $intoUserId, Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick two different accounts.');
        $from = User::query()->with('student')->findOrFail($fromUserId);
        $into = User::query()->with('student')->findOrFail($intoUserId);
        abort_if($from->deleted_at !== null, Response::HTTP_CONFLICT, 'The account to merge is already deleted.');
        abort_if($from->student !== null, Response::HTTP_UNPROCESSABLE_ENTITY, 'The account to merge has a student record; merge only an applicant account into a student.');

        $moved = DB::transaction(function () use ($from, $into) {
            $invoiceIds = DB::table('invoices')->where('user_id', $from->id)->pluck('id');
            DB::table('invoices')->whereIn('id', $invoiceIds)->update(['user_id' => $into->id, 'student_id' => $into->student?->id, 'updated_at' => now()]);
            $credo = DB::table('legacy_credo_payments')->where('user_id', $from->id)->whereNotNull('payment_id')->update(['user_id' => $into->id, 'updated_at' => now()]);
            $paid = (float) DB::table('invoices')->whereIn('id', $invoiceIds)->sum('amount_paid');

            return ['invoices' => $invoiceIds->all(), 'paid' => $paid, 'credoRows' => $credo];
        });
        app(UserModuleService::class)->deleteUserAccount($from->fresh(), $actor, $request);
        $this->audit->log(['userId' => $actor->id, 'action' => 'MERGE_ACCOUNT', 'entityType' => 'User', 'entityId' => $into->id,
            'oldValues' => ['fromUserId' => $from->id, 'fromEmail' => $from->email], 'newValues' => $moved]);

        return ['mergedFrom' => $from->email, 'into' => $into->email, 'invoicesMoved' => count($moved['invoices']), 'amountMoved' => $moved['paid'], 'credoRowsMoved' => $moved['credoRows']];
    }
}
