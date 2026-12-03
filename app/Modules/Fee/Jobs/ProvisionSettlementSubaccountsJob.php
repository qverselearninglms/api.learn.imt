<?php

namespace App\Modules\Fee\Jobs;

use App\Models\Payment\PaymentGateway;
use App\Models\Payment\SettlementAccount;
use App\Models\Payment\SettlementAccountGatewayLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Payment routing (proposal, 2026-09-29) §4 (automation table). On
 * settlement-account create, provisions a subaccount on every enabled,
 * split-capable gateway, PENDING -> LINKED/FAILED, retrying up to 3
 * times with backoff.
 *
 * **Credo needs no provisioning at all**, confirmed 2026-10-01 against
 * docs.credocentral.com/docs/settlement/dynamic — there is no subaccount
 * creation API; a split destination is just the raw bank code + account
 * number used directly in each transaction's `splitConfiguration`.
 * (PaymentGateway::needsSubaccountProvisioning() is false for it.) So
 * for Credo this job just marks the link LINKED immediately with a
 * synthetic `subaccount_code` = bankCode+accountNumber — the same string
 * SplitRuleService::entrySnapshot() needs as Credo's `accountId`. No
 * live call happens because none exists to make.
 *
 * **Any future provider that DOES need real provisioning** (one whose
 * `needsSubaccountProvisioning()` is true, e.g. flutterwave if it's ever
 * server-supported) is marked FAILED with an honest message instead of
 * a guessed call — the same reasoning as BankListService/
 * NameEnquiryUnavailableException: fabricating success for a call that
 * creates a real bank-settlement destination risks misdirecting real
 * money, worse than CredoGatewayClient's own documented callbackUrl-
 * casing bug that once silently misrouted a single checkout redirect.
 * Splits against such an account fall back to `applied: false, reason:
 * SUBACCOUNT_NOT_LINKED` — the proposal's own documented safe behavior
 * ("blocking a student's payment over a settlement setup gap is worse
 * than settling into the main merchant account"). Wire in the real call
 * inside provisionOn() below once a provider's endpoint is confirmed.
 */
class ProvisionSettlementSubaccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 60;

    public function __construct(private readonly int $settlementAccountId)
    {
    }

    public function handle(): void
    {
        $account = SettlementAccount::query()->find($this->settlementAccountId);
        if ($account === null) {
            return;
        }

        $gateways = PaymentGateway::query()->where('is_enabled', true)->get()->filter(fn (PaymentGateway $g) => $g->supportsSplit());

        foreach ($gateways as $gateway) {
            $this->provisionOn($account, $gateway);
        }
    }

    private function provisionOn(SettlementAccount $account, PaymentGateway $gateway): void
    {
        /** @var SettlementAccountGatewayLink $link */
        $link = SettlementAccountGatewayLink::query()->firstOrNew(['settlement_account_id' => $account->id, 'gateway_id' => $gateway->id]);
        if ($link->status === 'LINKED') {
            return; // idempotent per (account, gateway)
        }

        $link->attempts = ($link->attempts ?? 0) + 1;
        $link->last_attempt_at = now();

        if (! $gateway->needsSubaccountProvisioning()) {
            // Credo: nothing to provision — see this job's own docblock.
            $link->status = 'LINKED';
            $link->subaccount_code = $account->bank_code . $account->account_number;
            $link->message = null;
            $link->save();

            return;
        }

        // See this job's own docblock — the real gateway call is not yet safe to make for this provider.
        $link->status = 'FAILED';
        $link->message = 'Subaccount provisioning is not yet available for this provider — the real API endpoint has not been confirmed. Splits against this account fall back to unsplit.';
        $link->save();
    }
}
