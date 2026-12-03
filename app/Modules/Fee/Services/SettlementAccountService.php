<?php

namespace App\Modules\Fee\Services;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\Payment\SettlementAccount;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Exceptions\PaymentRoutingException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Payment routing (proposal, 2026-09-29) §3-5. */
class SettlementAccountService
{
    use ScopesByMajorProgram;

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return array{accountName: string} */
    public function resolveAccountName(string $bankCode, string $accountNumber): array
    {
        // See NameEnquiryUnavailableException's own docblock — no verified
        // Credo/FCMB account-resolve endpoint exists to call here yet.
        throw new NameEnquiryUnavailableException();
    }

    public function list(User $user, Request $request): array
    {
        $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);

        $query = SettlementAccount::query()->with('gatewayLinks')->orderBy('label');
        if ($scopeIds !== null) {
            $query->where(fn ($q) => $q->whereIn('major_program_id', $scopeIds)->orWhereNull('major_program_id'));
        }

        return $query->get()->map(fn (SettlementAccount $a) => $this->serialize($a))->values()->all();
    }

    /** @param array{majorProgramId: ?int, label: string, bankCode: string, accountNumber: string, isActive?: bool} $data */
    public function create(array $data, User $user): SettlementAccount
    {
        if ($data['majorProgramId'] === null) {
            abort_unless($user->hasAnyRole('super_admin'), Response::HTTP_FORBIDDEN, 'Only a super admin may create an institution-wide settlement account.');
        } else {
            $this->assertMajorProgramInScope($user, $data['majorProgramId']);
        }

        $bank = collect(BankListService::all())->firstWhere('code', $data['bankCode']);
        if ($bank === null) {
            throw PaymentRoutingException::make('VALIDATION', 'Unknown bank code.', ['field' => 'bankCode']);
        }

        // Confirmed live 2026-10-03 (real CI failure, twice): MySQL on
        // this environment can't combine a STORED generated column with
        // a foreign key on the same table at all, in either order — so
        // the DB-level "(bankCode, accountNumber) unique while active"
        // constraint the schema originally relied on had to be dropped
        // (see the migration's own note). Enforced here instead — a
        // soft-deleted account's pair is free to reuse, matching the
        // original design exactly, just checked in code rather than SQL.
        $duplicate = SettlementAccount::query()
            ->where('bank_code', $data['bankCode'])
            ->where('account_number', $data['accountNumber'])
            ->exists();
        if ($duplicate) {
            throw PaymentRoutingException::make('VALIDATION', 'This bank account is already registered.', ['field' => 'accountNumber']);
        }

        // API_CONTRACTS.md §5 — the server runs name enquiry itself and
        // stores the result; a client-sent accountName is never trusted.
        // Currently always 502s — see resolveAccountName()'s own docblock.
        $resolved = $this->resolveAccountName($data['bankCode'], $data['accountNumber']);

        /** @var SettlementAccount $account */
        $account = SettlementAccount::query()->create([
            'major_program_id' => $data['majorProgramId'],
            'label' => $data['label'],
            'bank_code' => $data['bankCode'],
            'bank_name' => $bank['name'],
            'account_number' => $data['accountNumber'],
            'account_name' => $resolved['accountName'],
            'is_active' => $data['isActive'] ?? true,
            'created_by' => $user->id,
        ]);

        $this->audit->log([
            'userId' => $user->id, 'action' => 'CREATE', 'entityType' => 'SettlementAccount', 'entityId' => $account->id,
            'newValues' => $account->only(['major_program_id', 'label', 'bank_code', 'account_number']),
        ]);

        dispatch(new \App\Modules\Fee\Jobs\ProvisionSettlementSubaccountsJob($account->id))->afterResponse();

        return $account->fresh('gatewayLinks');
    }

    /** @param array{label?: string, isActive?: bool} $data */
    public function update(SettlementAccount $account, array $data, User $user): SettlementAccount
    {
        $this->assertMajorProgramInScope($user, $account->major_program_id);

        if (($data['isActive'] ?? true) === false) {
            $this->assertNotInActiveSplitRule($account);
        }

        $old = $account->only(['label', 'is_active']);
        $account->fill(['label' => $data['label'] ?? $account->label, 'is_active' => $data['isActive'] ?? $account->is_active])->save();

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'SettlementAccount', 'entityId' => $account->id, 'oldValues' => $old, 'newValues' => $account->only(['label', 'is_active'])]);

        return $account->fresh('gatewayLinks');
    }

    public function delete(SettlementAccount $account, User $user): void
    {
        $this->assertMajorProgramInScope($user, $account->major_program_id);
        $this->assertNotInActiveSplitRule($account);

        $account->delete();

        $this->audit->log(['userId' => $user->id, 'action' => 'DELETE', 'entityType' => 'SettlementAccount', 'entityId' => $account->id, 'oldValues' => $account->only(['label', 'bank_code', 'account_number'])]);
    }

    /**
     * POST /payments/settlement-accounts/{id}/retry-provisioning —
     * Q-PR-7, closed 2026-10-04 ("yes, a manual retry action is
     * needed"). Re-runs the same provisioning job create() already
     * queues, synchronously so the caller sees the result immediately.
     * Idempotent per (account, gateway) — a link already LINKED is left
     * untouched; only PENDING/FAILED links are re-attempted.
     */
    public function retryProvisioning(SettlementAccount $account, User $user): SettlementAccount
    {
        $this->assertMajorProgramInScope($user, $account->major_program_id);

        \App\Modules\Fee\Jobs\ProvisionSettlementSubaccountsJob::dispatchSync($account->id);

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'SettlementAccount', 'entityId' => $account->id, 'newValues' => ['retriedProvisioning' => true]]);

        return $account->fresh('gatewayLinks');
    }

    private function assertNotInActiveSplitRule(SettlementAccount $account): void
    {
        $splitRuleIds = \App\Models\Payment\SplitRuleEntry::query()
            ->where('settlement_account_id', $account->id)
            ->whereHas('splitRule', fn ($q) => $q->where('is_active', true))
            ->pluck('split_rule_id')->unique()->values()->all();

        if ($splitRuleIds !== []) {
            throw PaymentRoutingException::make('ACCOUNT_IN_SPLIT_RULE', 'This account is used by an active split rule.', ['splitRuleIds' => $splitRuleIds], Response::HTTP_CONFLICT);
        }
    }

    public function serialize(SettlementAccount $a): array
    {
        return [
            'id' => $a->id,
            'majorProgramId' => $a->major_program_id,
            'majorProgramName' => $a->majorProgram?->name,
            'label' => $a->label,
            'bankCode' => $a->bank_code,
            'bankName' => $a->bank_name,
            'accountNumber' => $a->account_number,
            'accountName' => $a->account_name,
            'isActive' => (bool) $a->is_active,
            'gatewayLinks' => $a->gatewayLinks->map(fn ($l) => [
                'gatewayId' => $l->gateway_id, 'provider' => $l->gateway?->provider,
                'subaccountCode' => $l->subaccount_code, 'status' => $l->status, 'message' => $l->message,
            ])->values()->all(),
            'createdAt' => $a->created_at?->toISOString(),
            'updatedAt' => $a->updated_at?->toISOString(),
        ];
    }
}
