<?php

use App\Models\Configuration\Setting;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Services\GatewayProviderCatalog;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Payment routing (proposal, 2026-09-29) §6 — one-time move of today's
 * `credo_*`/`fcmb_*` Settings rows into real `payment_gateways`/
 * `gateway_credentials` rows, sets the institution default assignment to
 * whatever PaymentGatewayResolver::activeGatewayName() resolves to today
 * (Q-PR-4 — "the migration must set the default assignment to that
 * gateway so nothing changes on deploy"), and backfills `payments.
 * gateway_id` for every existing GATEWAY-method payment by matching its
 * stored `gateway` provider string to the row this migration just
 * created for that provider (unambiguous — this migration creates at
 * most one row per provider).
 *
 * Deliberately does NOT delete the old Settings rows (the proposal
 * suggests doing so "in the same deploy or a follow-up one" — left as a
 * follow-up here instead: safer to keep them readable for one release in
 * case anything still needs comparing against them, and this migration
 * was never run against a live environment before being written). A
 * `fcmb_settlement_account` Setting, if present, has no matching
 * credential field in GatewayProviderCatalog (settlement accounts are a
 * separate first-class system now) — copied nowhere, logged instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $byProvider = [];
            $providerSettingsFields = [
                'credo' => ['base_url', 'business_code', 'public_key', 'secret_key', 'webhook_token'],
                'fcmb' => ['base_url', 'business_id', 'secret_key'],
            ];

            foreach ($providerSettingsFields as $provider => $fields) {
                $rows = Setting::query()->where('group', $provider)->get();
                if ($rows->isEmpty()) {
                    continue;
                }

                $catalogFields = GatewayProviderCatalog::fieldNames($provider);
                $plainByKey = $rows->mapWithKeys(fn (Setting $s) => [$s->key => $s->value])->all();

                $publicOrSecretValue = $plainByKey["{$provider}_public_key"] ?? $plainByKey["{$provider}_secret_key"] ?? '';
                $isTest = (bool) preg_match('/^(sk|pk)_test_/', (string) $publicOrSecretValue);

                /** @var PaymentGateway $gateway */
                $gateway = PaymentGateway::query()->create([
                    'provider' => $provider,
                    'display_name' => ucfirst($provider) . ' (migrated)',
                    'environment' => $isTest ? 'TEST' : 'LIVE',
                    'is_enabled' => true,
                    'migrated_from_settings' => true,
                ]);

                $unmatched = [];
                foreach ($rows as $row) {
                    $field = str_starts_with($row->key, "{$provider}_") ? substr($row->key, strlen($provider) + 1) : $row->key;
                    if (! in_array($field, $catalogFields, true)) {
                        $unmatched[] = $row->key;

                        continue;
                    }

                    $credential = $gateway->credentials()->make(['field' => $field, 'is_secret' => GatewayProviderCatalog::isSecretField($provider, $field)]);
                    $credential->setPlainValue($row->value);
                    $credential->save();
                }

                if ($unmatched !== []) {
                    Log::warning('Payment routing migration: Settings keys with no matching gateway_credentials field — not copied', [
                        'provider' => $provider, 'gatewayId' => $gateway->id, 'unmatchedKeys' => $unmatched,
                    ]);
                }

                $byProvider[$provider] = $gateway->id;
            }

            // Q-PR-4 — whatever the server resolves as active today, so nothing changes on deploy.
            $currentProvider = app(PaymentGatewayResolver::class)->activeGatewayName();
            MajorProgramGatewayAssignment::query()->updateOrCreate(
                ['major_program_id' => null],
                ['gateway_id' => $byProvider[$currentProvider] ?? null]
            );

            foreach ($byProvider as $provider => $gatewayId) {
                DB::table('payments')->where('gateway', $provider)->whereNull('gateway_id')->update(['gateway_id' => $gatewayId]);
            }

            Log::info('Payment routing: migrated Settings rows to payment_gateways', ['providers' => array_keys($byProvider)]);
        });
    }

    public function down(): void
    {
        // Intentionally a no-op — the old Settings rows were never deleted
        // by up() (see this migration's own docblock), and the new rows
        // this created are reference data a rollback shouldn't silently
        // destroy out from under real payments that may have been
        // initiated against them since.
    }
};
