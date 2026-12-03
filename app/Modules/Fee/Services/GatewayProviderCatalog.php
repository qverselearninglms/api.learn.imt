<?php

namespace App\Modules\Fee\Services;

/**
 * Payment routing (proposal, 2026-09-29) §1 — GET /payments/gateway-providers.
 * Built from code, not a table: a new provider is a new array entry plus
 * (once confirmed against real docs) a real client class, not a schema
 * change.
 *
 * Q-PR-2 closed 2026-10-04: this deployment uses Credo and FCMB only, so
 * flutterwave — previously listed here with `serverSupported: false` as
 * an undecided third option for the Certificate programme — is removed.
 * The server's own catalog should list only what's actually
 * configurable, matching the portal's ENABLED_PROVIDERS filter. Adding a
 * real third provider later is still just a new catalog entry plus a
 * client class, per this class's own docblock above.
 *
 * `supportsSplit` on fcmb is false (Q-PR-1, undecided — no confirmed
 * evidence FCMB supports multi-recipient split settlement; its real API
 * does take a single `settlements` account, which is a different thing
 * — "where the money all goes", not "how it's divided").
 *
 * `needsSubaccountProvisioning` — confirmed 2026-10-01 against
 * docs.credocentral.com/docs/settlement/dynamic: Credo has NO subaccount
 * creation API at all. A split destination is just the raw bank code +
 * account number concatenated directly into each transaction's
 * `splitConfiguration` (no pre-registration step, no "subaccount code"
 * issued by anything) — settlement accounts are configured once on
 * Credo's own dashboard (Settings -> Business Information) and used
 * immediately. So `false` here for credo: ProvisionSettlementSubaccountsJob
 * treats it as instantly LINKED (synthetic — nothing to actually
 * provision), never FAILED. `true` is the safe default for any FUTURE
 * split-capable provider whose real subaccount API hasn't been
 * confirmed yet (flutterwave) — ProvisionSettlementSubaccountsJob marks
 * those FAILED honestly rather than guess at an unverified endpoint.
 */
final class GatewayProviderCatalog
{
    /** @return array<int, array{provider: string, name: string, serverSupported: bool, supportsSplit: bool, splitTypes: list<string>, needsSubaccountProvisioning: bool, credentialFields: list<array{field: string, label: string, secret: bool, required: bool, placeholder: ?string}>}> */
    public static function all(): array
    {
        return [
            [
                'provider' => 'credo',
                'name' => 'Credo',
                'serverSupported' => true,
                'supportsSplit' => true,
                'splitTypes' => ['PERCENTAGE', 'FLAT'],
                'needsSubaccountProvisioning' => false,
                'credentialFields' => [
                    ['field' => 'public_key', 'label' => 'Public key', 'secret' => false, 'required' => true, 'placeholder' => '0PUB… (demo) / 1PUB… (live)'],
                    ['field' => 'secret_key', 'label' => 'Secret key', 'secret' => true, 'required' => true, 'placeholder' => '0PRI… (demo) / 1PRI… (live)'],
                    ['field' => 'webhook_token', 'label' => 'Webhook token', 'secret' => true, 'required' => false, 'placeholder' => null],
                    ['field' => 'base_url', 'label' => 'Base URL', 'secret' => false, 'required' => false, 'placeholder' => 'https://api.credocentral.com'],
                    ['field' => 'business_code', 'label' => 'Business code', 'secret' => false, 'required' => false, 'placeholder' => null],
                    // Credo "Service ID" (serviceCode) every payment is tagged with unless its fee type has its own (2026-11-25).
                    ['field' => 'service_code', 'label' => 'Service ID (default)', 'secret' => false, 'required' => false, 'placeholder' => 'e.g. 0013098YA2VG'],
                ],
            ],
            [
                'provider' => 'fcmb',
                'name' => 'FCMB',
                'serverSupported' => true,
                'supportsSplit' => false,
                'splitTypes' => [],
                'needsSubaccountProvisioning' => false, // moot while supportsSplit is false — no entry is ever built for it to gate.
                'credentialFields' => [
                    ['field' => 'base_url', 'label' => 'Base URL', 'secret' => false, 'required' => false, 'placeholder' => 'https://api.clnx.io/api/v1/public'],
                    ['field' => 'business_id', 'label' => 'Business ID', 'secret' => false, 'required' => true, 'placeholder' => null],
                    ['field' => 'secret_key', 'label' => 'Secret key', 'secret' => true, 'required' => true, 'placeholder' => null],
                ],
            ],
            // 2026-10-14 — TransactPayGatewayClient (hosted checkout). No split
            // settlement. Test vs live is decided by the keys (…-TEST-…), not
            // the URL: both modes use one host.
            [
                'provider' => 'transactpay',
                'name' => 'TransactPay',
                'serverSupported' => true,
                'supportsSplit' => false,
                'splitTypes' => [],
                'needsSubaccountProvisioning' => false,
                'credentialFields' => [
                    ['field' => 'public_key', 'label' => 'Public key', 'secret' => false, 'required' => true, 'placeholder' => 'PGW-PUBLICKEY-…'],
                    ['field' => 'secret_key', 'label' => 'Secret key', 'secret' => true, 'required' => true, 'placeholder' => 'PGW-SECRETKEY-…'],
                    ['field' => 'encryption_key', 'label' => 'Encryption key', 'secret' => true, 'required' => true, 'placeholder' => 'From API Keys & Webhooks'],
                    ['field' => 'webhook_secret', 'label' => 'Webhook secret', 'secret' => true, 'required' => false, 'placeholder' => 'Optional — add ?secret=<value> to the webhook URL'],
                    ['field' => 'base_url', 'label' => 'Base URL', 'secret' => false, 'required' => false, 'placeholder' => 'https://payment-api-service.transactpay.ai'],
                ],
            ],
        ];
    }

    public static function find(string $provider): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['provider'] === $provider) {
                return $entry;
            }
        }

        return null;
    }

    public static function exists(string $provider): bool
    {
        return self::find($provider) !== null;
    }

    public static function isSecretField(string $provider, string $field): bool
    {
        foreach (self::find($provider)['credentialFields'] ?? [] as $entry) {
            if ($entry['field'] === $field) {
                return $entry['secret'];
            }
        }

        // Unmatched key (not in the catalog) — treat as secret by default, the
        // safer side to err on for anything resembling a credential.
        return true;
    }

    /** @return list<string> */
    public static function fieldNames(string $provider): array
    {
        return array_column(self::find($provider)['credentialFields'] ?? [], 'field');
    }
}
