<?php

namespace App\Modules\Fee\Services;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\PaymentGateway;
use App\Models\Payment\SettlementAccount;
use App\Models\Payment\SplitRule;
use App\Models\Payment\SplitRuleEntry;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Exceptions\PaymentRoutingException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Payment routing (proposal, 2026-09-29) §4, §7. */
class SplitRuleService
{
    use ScopesByMajorProgram;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function list(User $user, Request $request): array
    {
        $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);

        $query = SplitRule::query()->with(['entries', 'feeType']);
        if ($scopeIds !== null) {
            $query->whereIn('major_program_id', $scopeIds);
        }
        if ($request->filled('majorProgramId')) {
            $query->where('major_program_id', $request->integer('majorProgramId'));
        }

        return $query->get()->map(fn (SplitRule $r) => $this->serialize($r))->values()->all();
    }

    /**
     * @param array{id?: int, majorProgramId: int, feeTypeId: ?int, feeBearer?: string, isActive?: bool, entries: list<array{settlementAccountId: int, splitType: string, value: float, isDefault: bool}>} $data
     */
    public function upsert(array $data, User $user): SplitRule
    {
        $this->assertMajorProgramInScope($user, $data['majorProgramId']);
        $this->validateEntries($data['entries'], $data['majorProgramId']);

        if (isset($data['feeTypeId']) && $data['feeTypeId'] !== null) {
            $feeType = FeeType::query()->find($data['feeTypeId']);
            if ($feeType === null || ($feeType->major_program_id !== null && $feeType->major_program_id !== $data['majorProgramId'])) {
                throw PaymentRoutingException::make('VALIDATION', 'This fee type belongs to another major program.', ['field' => 'feeTypeId']);
            }
        }

        return DB::transaction(function () use ($data, $user) {
            /** @var SplitRule $rule */
            if (isset($data['id'])) {
                $rule = SplitRule::query()->findOrFail($data['id']);
                if ($rule->major_program_id !== $data['majorProgramId']) {
                    throw PaymentRoutingException::make('VALIDATION', 'majorProgramId cannot change on an existing rule.', ['field' => 'majorProgramId']);
                }
                $this->assertMajorProgramInScope($user, $rule->major_program_id);
            } else {
                $rule = new SplitRule(['major_program_id' => $data['majorProgramId']]);
            }

            $isActive = $data['isActive'] ?? true;
            if ($isActive) {
                $conflict = SplitRule::query()
                    ->where('major_program_id', $data['majorProgramId'])
                    ->where('fee_type_id', $data['feeTypeId'] ?? null)
                    ->where('is_active', true)
                    ->when($rule->exists, fn ($q) => $q->where('id', '!=', $rule->id))
                    ->first();
                if ($conflict !== null) {
                    throw PaymentRoutingException::make('SPLIT_RULE_EXISTS', 'An active rule already exists for this major program and fee type.', ['splitRuleId' => $conflict->id], Response::HTTP_CONFLICT);
                }
            }

            $rule->fee_type_id = $data['feeTypeId'] ?? null;
            $rule->fee_bearer = $data['feeBearer'] ?? 'INSTITUTION';
            $rule->is_active = $isActive;
            $rule->updated_by = $user->id;
            $rule->save();

            $rule->entries()->delete();
            foreach ($data['entries'] as $i => $entry) {
                SplitRuleEntry::query()->create([
                    'split_rule_id' => $rule->id,
                    'settlement_account_id' => $entry['settlementAccountId'],
                    'split_type' => $entry['splitType'],
                    'value' => $entry['isDefault'] ? 0 : $entry['value'],
                    'is_default' => $entry['isDefault'],
                    'sort_order' => $i,
                ]);
            }

            $this->audit->log([
                'userId' => $user->id, 'action' => $rule->wasRecentlyCreated ? 'CREATE' : 'UPDATE', 'entityType' => 'SplitRule', 'entityId' => $rule->id,
                'newValues' => ['majorProgramId' => $rule->major_program_id, 'feeTypeId' => $rule->fee_type_id, 'feeBearer' => $rule->fee_bearer, 'isActive' => $rule->is_active, 'entries' => $data['entries']],
            ]);

            return $rule->fresh('entries');
        });
    }

    public function delete(SplitRule $rule, User $user): void
    {
        $this->assertMajorProgramInScope($user, $rule->major_program_id);

        $rule->delete();

        $this->audit->log(['userId' => $user->id, 'action' => 'DELETE', 'entityType' => 'SplitRule', 'entityId' => $rule->id, 'oldValues' => $rule->only(['major_program_id', 'fee_type_id'])]);
    }

    /** @param list<array{settlementAccountId: int, splitType: string, value: float, isDefault: bool}> $entries */
    private function validateEntries(array $entries, int $majorProgramId): void
    {
        if ($entries === []) {
            throw PaymentRoutingException::make('VALIDATION', 'At least one entry is required.', ['field' => 'entries']);
        }

        $defaults = array_filter($entries, fn ($e) => $e['isDefault']);
        if (count($defaults) !== 1) {
            throw PaymentRoutingException::make('VALIDATION', 'Exactly one entry must be the default.', ['field' => 'entries']);
        }

        $accountIds = array_column($entries, 'settlementAccountId');
        if (count($accountIds) !== count(array_unique($accountIds))) {
            throw PaymentRoutingException::make('VALIDATION', 'The same settlement account cannot appear twice.', ['field' => 'entries']);
        }

        $accounts = SettlementAccount::query()->whereIn('id', $accountIds)->get()->keyBy('id');
        $percentageSum = 0.0;

        foreach ($entries as $i => $entry) {
            $account = $accounts->get($entry['settlementAccountId']);
            if ($account === null || ! $account->is_active || ($account->major_program_id !== null && $account->major_program_id !== $majorProgramId)) {
                throw PaymentRoutingException::make('VALIDATION', 'Every account must be active and in this major program or institution-wide.', ['field' => "entries.{$i}.settlementAccountId"]);
            }

            if ($entry['isDefault']) {
                continue; // value ignored/stored as 0
            }

            if ($entry['splitType'] === 'PERCENTAGE') {
                if ($entry['value'] <= 0 || $entry['value'] > 100) {
                    throw PaymentRoutingException::make('VALIDATION', 'A percentage value must be greater than 0 and at most 100.', ['field' => "entries.{$i}.value"]);
                }
                $percentageSum += $entry['value'];
            } elseif ($entry['splitType'] === 'FLAT') {
                if ($entry['value'] <= 0 || round($entry['value'], 2) !== round($entry['value'], 2)) {
                    throw PaymentRoutingException::make('VALIDATION', 'A flat value must be greater than 0, with at most 2 decimal places.', ['field' => "entries.{$i}.value"]);
                }
            } else {
                throw PaymentRoutingException::make('VALIDATION', 'splitType must be PERCENTAGE or FLAT.', ['field' => "entries.{$i}.splitType"]);
            }
        }

        if ($percentageSum > 100) {
            throw PaymentRoutingException::make('VALIDATION', 'Percentage entries sum to more than 100.', ['field' => 'entries']);
        }
    }

    /**
     * API_CONTRACTS.md §3/§7 — the active rule for this invoice's fee
     * type, else the program-wide rule (feeTypeId null), else none.
     */
    public function resolveForInvoice(Invoice $invoice, int $majorProgramId): ?SplitRule
    {
        return SplitRule::query()->with('entries.settlementAccount.gatewayLinks')
            ->where('major_program_id', $majorProgramId)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('fee_type_id', $invoice->fee_type_id)->orWhereNull('fee_type_id'))
            ->orderByRaw('fee_type_id IS NULL') // the fee-type-specific rule (fee_type_id NOT NULL) sorts first
            ->first();
    }

    /**
     * Computes the split for $amountNaira against $rule on $gateway,
     * entirely in kobo integers (README §3) — percentage shares round
     * down, the default entry takes the remainder so the parts always
     * sum to the amount paid exactly. Returns the full snapshot to store
     * on `payments.split_snapshot`, `applied: false` with a reason if the
     * gateway can't split or no entry has a LINKED subaccount on it yet
     * (see ProvisionSettlementSubaccountsJob's own docblock — true for
     * every gateway today).
     *
     * @return array{applied: bool, reason: ?string, splitRuleId: ?int, feeBearer: ?string, amount: float, entries: list<array{settlementAccountId: int, subaccountCode: ?string, splitType: string, value: float, isDefault: bool, share: float}>}
     */
    public function buildSnapshot(?SplitRule $rule, PaymentGateway $gateway, float $amountNaira): array
    {
        if ($rule === null) {
            return ['applied' => false, 'reason' => 'NO_RULE', 'splitRuleId' => null, 'feeBearer' => null, 'amount' => $amountNaira, 'entries' => []];
        }
        if (! $gateway->supportsSplit()) {
            return ['applied' => false, 'reason' => 'GATEWAY_NO_SPLIT', 'splitRuleId' => $rule->id, 'feeBearer' => $rule->fee_bearer, 'amount' => $amountNaira, 'entries' => []];
        }

        $unlinked = $rule->entries->first(fn (SplitRuleEntry $e) => ! $e->settlementAccount->isLinkedTo($gateway->id));
        if ($unlinked !== null) {
            return ['applied' => false, 'reason' => 'SUBACCOUNT_NOT_LINKED', 'splitRuleId' => $rule->id, 'feeBearer' => $rule->fee_bearer, 'amount' => $amountNaira, 'entries' => []];
        }

        $amountKobo = (int) round($amountNaira * 100);
        $remainingKobo = $amountKobo;
        $entries = [];

        foreach ($rule->entries as $entry) {
            if ($entry->is_default) {
                continue;
            }
            $shareKobo = $entry->split_type === 'PERCENTAGE'
                ? (int) floor($amountKobo * ((float) $entry->value / 100))
                : (int) round((float) $entry->value * 100);
            $shareKobo = min($shareKobo, $remainingKobo);
            $remainingKobo -= $shareKobo;

            $entries[] = $this->entrySnapshot($entry, $gateway, $shareKobo);
        }

        if ($remainingKobo < 0) {
            throw PaymentRoutingException::make('SPLIT_EXCEEDS_AMOUNT', 'The split rule\'s flat and percentage entries exceed the amount being paid.');
        }

        $default = $rule->entries->firstWhere('is_default', true);
        if ($default !== null) {
            $entries[] = $this->entrySnapshot($default, $gateway, $remainingKobo);
        }

        return [
            'applied' => true, 'reason' => null, 'splitRuleId' => $rule->id, 'feeBearer' => $rule->fee_bearer,
            'amount' => $amountNaira, 'entries' => $entries,
        ];
    }

    /**
     * Maps an `applied: true` split_snapshot (this app's own
     * PERCENTAGE/FLAT/bool shape, per API_CONTRACTS.md §5) into Credo's
     * real wire format for `POST /transaction/initialize`'s
     * `splitConfiguration` field — confirmed 2026-10-01 against
     * docs.credocentral.com/docs/settlement/dynamic, NOT yet confirmed
     * against a live sandbox call (see CredoGatewayClient::
     * initializeCheckout()'s own docblock on this parameter). Returns
     * null when nothing should be sent (unapplied snapshot, or a
     * provider other than credo — only Credo's real field shape has been
     * confirmed at all).
     *
     * @return list<array{accountId: string, splitType: int, splitValue: float, isDefault: int}>|null
     */
    public function toCredoSplitConfiguration(array $snapshot, PaymentGateway $gateway): ?array
    {
        if (! $snapshot['applied'] || $gateway->provider !== 'credo' || $snapshot['entries'] === []) {
            return null;
        }

        return array_map(fn (array $e) => [
            'accountId' => (string) $e['subaccountCode'],
            'splitType' => $e['splitType'] === 'PERCENTAGE' ? 0 : 1,
            'splitValue' => $e['isDefault'] ? 0 : ($e['splitType'] === 'PERCENTAGE' ? $e['value'] : round($e['value'] * 100)),
            'isDefault' => $e['isDefault'] ? 1 : 0,
        ], $snapshot['entries']);
    }

    private function entrySnapshot(SplitRuleEntry $entry, PaymentGateway $gateway, int $shareKobo): array
    {
        return [
            'settlementAccountId' => $entry->settlement_account_id,
            'subaccountCode' => $entry->settlementAccount->linkedSubaccountCodeFor($gateway->id),
            'splitType' => $entry->split_type,
            'value' => (float) $entry->value,
            'isDefault' => (bool) $entry->is_default,
            'share' => round($shareKobo / 100, 2),
        ];
    }

    public function serialize(SplitRule $r): array
    {
        return [
            'id' => $r->id,
            'majorProgramId' => $r->major_program_id,
            'feeTypeId' => $r->fee_type_id,
            'feeTypeName' => $r->feeType?->name,
            'feeBearer' => $r->fee_bearer,
            'isActive' => (bool) $r->is_active,
            'entries' => $r->entries->map(fn (SplitRuleEntry $e) => [
                'settlementAccountId' => $e->settlement_account_id, 'splitType' => $e->split_type, 'value' => (float) $e->value, 'isDefault' => (bool) $e->is_default,
            ])->values()->all(),
            'updatedAt' => $r->updated_at?->toISOString(),
        ];
    }
}
