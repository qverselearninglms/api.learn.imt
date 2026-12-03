<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\GatewayAssignmentHistory;
use App\Models\Payment\GatewayCredential;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\PaymentGateway;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use App\Modules\Fee\Exceptions\PaymentRoutingException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Payment routing (proposal, 2026-09-29) §2 — gateway CRUD and the /test action. */
class PaymentGatewayAdminService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly PaymentGatewayResolver $resolver,
    ) {
    }

    public function list(): array
    {
        return PaymentGateway::query()->with('credentials')->orderBy('provider')->orderBy('id')->get()
            ->map(fn (PaymentGateway $g) => $this->serialize($g))->values()->all();
    }

    /** @param array{provider: string, displayName: string, environment?: string, isEnabled?: bool, credentials?: array<string, ?string>} $data */
    public function create(array $data, User $actor): PaymentGateway
    {
        $provider = $data['provider'];
        $catalogEntry = GatewayProviderCatalog::find($provider);
        if ($catalogEntry === null) {
            throw PaymentRoutingException::make('VALIDATION', "Unknown provider \"{$provider}\".", ['field' => 'provider']);
        }

        $credentials = $data['credentials'] ?? [];
        $this->assertKnownFields($provider, $credentials);

        $isEnabled = $data['isEnabled'] ?? true;
        if ($isEnabled) {
            $this->assertRequiredFieldsPresent($catalogEntry, $credentials);
        }

        return DB::transaction(function () use ($provider, $data, $credentials, $isEnabled, $actor) {
            /** @var PaymentGateway $gateway */
            $gateway = PaymentGateway::query()->create([
                'provider' => $provider,
                'display_name' => $data['displayName'],
                'environment' => $data['environment'] ?? 'LIVE',
                'is_enabled' => $isEnabled,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->writeCredentials($gateway, $provider, $credentials);
            $this->syncEnvironment($gateway->fresh('credentials'), array_intersect(PaymentGateway::environmentFields($provider), GatewayProviderCatalog::fieldNames($provider)) !== []);
            $gateway->refresh();

            $this->audit->log([
                'userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'PaymentGateway', 'entityId' => $gateway->id,
                'newValues' => ['provider' => $provider, 'displayName' => $gateway->display_name, 'environment' => $gateway->environment, 'isEnabled' => $isEnabled],
            ]);

            if ($isEnabled && $gateway->supportsSplit()) {
                $this->provisionExistingAccounts();
            }

            return $gateway->fresh('credentials');
        });
    }

    /** @param array{displayName?: string, environment?: string, isEnabled?: bool, credentials?: array<string, ?string>} $data */
    public function update(PaymentGateway $gateway, array $data, User $actor): PaymentGateway
    {
        $credentialsChanged = array_key_exists('credentials', $data) && $data['credentials'] !== [];
        $credentials = $data['credentials'] ?? [];
        $this->assertKnownFields($gateway->provider, $credentials);

        $willBeEnabled = $data['isEnabled'] ?? $gateway->is_enabled;
        if ($willBeEnabled && ! $gateway->is_enabled) {
            // Re-enabling: the merged credential set (existing + this call's changes) must satisfy every required field.
            $gateway->load('credentials');
            $merged = collect(GatewayProviderCatalog::fieldNames($gateway->provider))
                ->mapWithKeys(fn (string $f) => [$f => $credentials[$f] ?? $gateway->credentialValue($f)]);
            $this->assertRequiredFieldsPresent(GatewayProviderCatalog::find($gateway->provider), $merged->all());
        }
        if (! ($data['isEnabled'] ?? true) && $gateway->is_enabled) {
            $this->assertNotInUse($gateway, 'disabled');
        }

        $old = $gateway->only(['display_name', 'environment', 'is_enabled', 'allow_test_payments']);

        return DB::transaction(function () use ($gateway, $data, $credentials, $credentialsChanged, $old, $actor) {
            $gateway->fill([
                'display_name' => $data['displayName'] ?? $gateway->display_name,
                'environment' => $data['environment'] ?? $gateway->environment,
                'is_enabled' => $data['isEnabled'] ?? $gateway->is_enabled,
                'allow_test_payments' => $data['allowTestPayments'] ?? $gateway->allow_test_payments,
                'updated_by' => $actor->id,
            ]);
            if ($credentialsChanged) {
                $gateway->health_status = 'UNKNOWN';
                $gateway->health_checked_at = null;
                $gateway->health_message = null;
            }
            $gateway->save();

            if ($credentialsChanged) {
                $this->writeCredentials($gateway, $gateway->provider, $credentials);
            }
            $this->syncEnvironment($gateway->fresh('credentials'), array_intersect(PaymentGateway::environmentFields($gateway->provider), array_keys($credentials)) !== []);

            $this->audit->log([
                'userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PaymentGateway', 'entityId' => $gateway->id,
                'oldValues' => $old, 'newValues' => $gateway->fresh()->only(['display_name', 'environment', 'is_enabled', 'allow_test_payments']),
            ]);

            if ($gateway->is_enabled && ! $old['is_enabled'] && $gateway->supportsSplit()) {
                $this->provisionExistingAccounts();
            }

            return $gateway->fresh('credentials');
        });
    }

    /**
     * Automation table (README §4) — "[provisioning] also runs for
     * existing active accounts when a split-capable gateway is created
     * or enabled." One job per active settlement account; each job is
     * itself idempotent per (account, gateway) — see
     * ProvisionSettlementSubaccountsJob.
     */
    private function provisionExistingAccounts(): void
    {
        \App\Models\Payment\SettlementAccount::query()->where('is_active', true)->pluck('id')
            ->each(fn (int $id) => dispatch(new \App\Modules\Fee\Jobs\ProvisionSettlementSubaccountsJob($id))->afterResponse());
    }

    /**
     * Any gateway can be deleted (2026-10-27), even the default or one
     * assigned to programs: it is unassigned everywhere first (each change
     * recorded in gateway_assignment_history), so routing never points at a
     * deleted row — the default or program then has no gateway until an
     * admin picks one. The delete is soft, and resolveForPayment() looks up
     * trashed rows, so its PENDING payments still verify and the webhook /
     * reconcile job still settle them.
     */
    public function delete(PaymentGateway $gateway, User $actor): void
    {
        $unassigned = DB::transaction(function () use ($gateway, $actor): array {
            $assignments = MajorProgramGatewayAssignment::query()
                ->where(fn ($q) => $q->where('gateway_id', $gateway->id)->orWhere('fallback_gateway_id', $gateway->id))
                ->lockForUpdate()->get();

            foreach ($assignments as $assignment) {
                if ($assignment->gateway_id === $gateway->id) {
                    GatewayAssignmentHistory::query()->create([
                        'major_program_id' => $assignment->major_program_id,
                        'from_gateway_id' => $gateway->id,
                        'to_gateway_id' => null,
                        'reason' => "Gateway \"{$gateway->display_name}\" was deleted.",
                        'trigger' => 'MANUAL',
                        'changed_by' => $actor->id,
                        'changed_at' => now(),
                    ]);
                }
                $assignment->update(array_merge(
                    $assignment->gateway_id === $gateway->id ? ['gateway_id' => null, 'failover_active' => false] : [],
                    $assignment->fallback_gateway_id === $gateway->id ? ['fallback_gateway_id' => null, 'auto_failover' => false, 'failover_active' => false] : [],
                    ['updated_by' => $actor->id],
                ));
            }

            $gateway->delete();

            return $assignments->map(fn ($a) => $a->major_program_id === null ? 'default' : $a->major_program_id)->values()->all();
        });

        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'PaymentGateway', 'entityId' => $gateway->id, 'oldValues' => $gateway->only(['provider', 'display_name']) + ['unassignedFrom' => $unassigned]]);
    }

    /**
     * POST /payments/gateways/{id}/test — "the cheapest authenticated
     * endpoint", per provider. Credo: GET the verify endpoint for a
     * throwaway reference — a 401/403 proves the key is rejected; any
     * other response (including a real "not found") proves the server
     * accepted the Authorization header, which is all this needs to
     * confirm. FCMB: the token-mint endpoint IS the cheapest authenticated
     * call by design (api-token.md) — a real token back means the secret
     * key and business id are both correct.
     */
    public function test(PaymentGateway $gateway, User $actor): array
    {
        $result = $this->checkHealth($gateway);

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PaymentGateway', 'entityId' => $gateway->id, 'newValues' => ['action' => 'test', 'status' => $result['status'], 'message' => $result['message']]]);

        return $result;
    }

    /**
     * The actual connectivity check, shared by the admin-triggered
     * POST .../test (above, which also writes an audit log row) and
     * ProgramGatewayHealthCheckJob's routine every-5-minutes sweep (which
     * deliberately does NOT audit-log every run — that would be pure
     * noise, not a meaningful admin action).
     */
    public function checkHealth(PaymentGateway $gateway): array
    {
        if (! $gateway->isServerSupported()) {
            throw PaymentRoutingException::make('GATEWAY_NOT_SUPPORTED', "\"{$gateway->provider}\" has no server client yet.");
        }

        $checkedAt = now();
        // Credo keys say what they are (2026-11-18): 0PUB/0PRI demo,
        // 1PUB/1PRI live. A mismatch is named exactly instead of a bare 403.
        if (strtolower($gateway->provider) === 'credo' && ($keyProblem = self::credoKeyProblem($gateway)) !== null) {
            $gateway->update(['health_status' => 'FAILED', 'health_checked_at' => $checkedAt, 'health_message' => mb_substr($keyProblem, 0, 255)]);

            return ['status' => 'FAILED', 'message' => $keyProblem, 'checkedAt' => $checkedAt->toIso8601String()];
        }
        try {
            $client = $this->resolver->resolveGateway($gateway);
            $client->verifyTransaction('payment-routing-connectivity-check-' . $checkedAt->timestamp);
            $status = 'OK';
            $message = null;
        } catch (GatewayHttpException $e) {
            // The check looks up a made-up reference, so the gateway saying
            // "not found" (any non-auth 4xx) means it was reached AND accepted
            // the keys — a pass. 401/403 = keys rejected; 5xx = gateway down.
            $keysAccepted = ! $e->isAuthFailure() && $e->status < 500;
            $status = $keysAccepted ? 'OK' : 'FAILED';
            $message = match (true) {
                $keysAccepted => 'Connected; keys accepted.',
                // Credo answers 401 for an unknown key and 403 "Access denied"
                // for a key it knows that may not call verify: in practice
                // the Secret key field holds the PUBLIC key, or a secret key
                // of another Credo business/environment (2026-11-18).
                $e->isAuthFailure() && $e->status === 403 && strtolower($gateway->provider) === 'credo' => 'Credo refused this server (HTTP 403 ' . ($e->gatewayMessage ?: 'Access denied') . '). ' . self::credoDiagnostics($gateway) . ' If the same keys work from another computer, ask Credo to allow this server IP.',
                $e->isAuthFailure() => "Keys rejected (HTTP {$e->status})" . ($e->gatewayMessage ? ": {$e->gatewayMessage}" : '') . '. Check the keys match this base URL (demo keys with the demo URL, live keys with the live URL).',
                default => "Gateway error (HTTP {$e->status})" . ($e->gatewayMessage ? ": {$e->gatewayMessage}" : ''),
            };
        } catch (\Throwable $e) {
            $status = 'FAILED';
            $message = $e->getMessage();
        }
        // health_message is VARCHAR(255): a gateway's full error body used to
        // overflow it and turn the check into a 500 (2026-10-13).
        // Only the stored copy is cut; the admin sees the whole message.
        $gateway->update([
            'health_status' => $status,
            'health_checked_at' => $checkedAt,
            'health_message' => $message === null ? null : mb_substr($message, 0, 255),
            'consecutive_ok' => $status === 'OK' ? $gateway->consecutive_ok + 1 : 0,
            'consecutive_failed' => $status === 'FAILED' ? $gateway->consecutive_failed + 1 : 0,
        ]);

        return ['status' => $status, 'message' => $message, 'checkedAt' => $checkedAt->toISOString()];
    }

    /**
     * 2026-10-13, automation: the environment label is whatever the
     * credentials point at (the base URL; TransactPay's keys) whenever they're saved — LIVE vs
     * TEST can't contradict it, and pasting the live URL + live keys is all
     * it takes to go live (an empty Credo URL means live). "Allow test
     * payments" switches itself off once the gateway is live — so it can't
     * silently re-allow demo payments if demo credentials come back later.
     */
    private function syncEnvironment(PaymentGateway $gateway, bool $followBaseUrl): void
    {
        if ($followBaseUrl) {
            $gateway->environment = $gateway->effectiveEnvironment();
        }
        if (! $gateway->isTestMode()) {
            $gateway->allow_test_payments = false;
        }
        $gateway->save();
    }

    public function serialize(PaymentGateway $g): array
    {
        $catalogEntry = GatewayProviderCatalog::find($g->provider) ?? ['credentialFields' => []];
        $byField = $g->credentials->keyBy('field');

        $credentials = collect($catalogEntry['credentialFields'])->map(function (array $field) use ($byField) {
            /** @var GatewayCredential|null $row */
            $row = $byField->get($field['field']);

            return [
                'field' => $field['field'],
                'label' => $field['label'],
                'secret' => $field['secret'],
                'isSet' => $row?->isSet() ?? false,
                'maskedValue' => $field['secret'] ? $row?->maskedValue() : null,
                'value' => $field['secret'] ? null : $row?->plainValue(),
            ];
        })->values()->all();

        $assignedMajorProgramIds = MajorProgramGatewayAssignment::query()
            ->whereNotNull('major_program_id')
            ->where(fn ($q) => $q->where('gateway_id', $g->id)->orWhere('fallback_gateway_id', $g->id))
            ->pluck('major_program_id')->unique()->values()->all();

        return [
            'id' => $g->id,
            'provider' => $g->provider,
            'displayName' => $g->display_name,
            'environment' => $g->environment,
            // 2026-10-10: what the base URL really points at (TEST = Credo
            // demo, no real money). Differs from `environment` when the label
            // and the credentials disagree — shown as a warning in the portal.
            'effectiveEnvironment' => $g->effectiveEnvironment(),
            'isTestMode' => $g->isTestMode(),
            'allowTestPayments' => (bool) $g->allow_test_payments,
            // Test payments are refused right now (test mode on the live
            // server, not allowed) — the portal shows why and the switch.
            'testPaymentsBlocked' => $g->testPaymentsBlocked(),
            'isEnabled' => (bool) $g->is_enabled,
            'credentials' => $credentials,
            'webhookUrl' => rtrim((string) config('app.url'), '/') . '/api/v1/fees/payments/webhook/' . $g->id,
            'health' => ['status' => $g->health_status, 'checkedAt' => $g->health_checked_at?->toISOString(), 'message' => $g->health_message],
            'assignedMajorProgramIds' => $assignedMajorProgramIds,
            'createdAt' => $g->created_at?->toISOString(),
            'updatedAt' => $g->updated_at?->toISOString(),
        ];
    }

    private function writeCredentials(PaymentGateway $gateway, string $provider, array $credentials): void
    {
        foreach ($credentials as $field => $value) {
            if ($value === null) {
                continue; // omitted — keep the current value (secret or plain)
            }
            $isSecret = GatewayProviderCatalog::isSecretField($provider, $field);
            /** @var GatewayCredential $row */
            $row = GatewayCredential::query()->firstOrNew(['gateway_id' => $gateway->id, 'field' => $field]);
            $row->is_secret = $isSecret;
            // A secret sent blank is "omitted" (keep current) per API_CONTRACTS
            // — only a plain field clears on "". A secret can only ever be
            // cleared by a later credential rotation, never by a blank PATCH,
            // so a payment flow never silently loses a working key.
            if ($isSecret && $value === '') {
                continue;
            }
            $row->setPlainValue($value === '' ? null : $value);
            $row->save();
        }
    }

    private function assertKnownFields(string $provider, array $credentials): void
    {
        $known = GatewayProviderCatalog::fieldNames($provider);
        foreach (array_keys($credentials) as $field) {
            if (! in_array($field, $known, true)) {
                throw PaymentRoutingException::make('VALIDATION', "\"{$field}\" is not a credential field for \"{$provider}\".", ['field' => "credentials.{$field}"]);
            }
        }
    }

    private function assertRequiredFieldsPresent(array $catalogEntry, array $credentials): void
    {
        foreach ($catalogEntry['credentialFields'] as $field) {
            if (! $field['required']) {
                continue;
            }
            $value = $credentials[$field['field']] ?? null;
            if ($value === null || $value === '') {
                throw PaymentRoutingException::make('VALIDATION', "\"{$field['label']}\" is required to enable this gateway.", ['field' => "credentials.{$field['field']}"]);
            }
        }
    }

    private function assertNotInUse(PaymentGateway $gateway, string $verb): void
    {
        $majorProgramIds = MajorProgramGatewayAssignment::query()
            ->whereNotNull('major_program_id')
            ->where(fn ($q) => $q->where('gateway_id', $gateway->id)->orWhere('fallback_gateway_id', $gateway->id))
            ->pluck('major_program_id')->unique()->values()->all();
        $isDefault = MajorProgramGatewayAssignment::query()->whereNull('major_program_id')->where('gateway_id', $gateway->id)->exists();

        if ($majorProgramIds !== [] || $isDefault) {
            throw PaymentRoutingException::make('GATEWAY_IN_USE', "This gateway is assigned and cannot be {$verb} — reassign it first.", [
                'majorProgramIds' => $majorProgramIds, 'isDefault' => $isDefault, 'pendingPayments' => 0,
            ], Response::HTTP_CONFLICT);
        }
    }

    /** Why a Credo gateway's keys can't work together, from their prefixes; null if they look right. */
    public static function credoKeyProblem(PaymentGateway $gateway): ?string
    {
        $public = trim((string) $gateway->credentialValue('public_key'));
        $secret = trim((string) $gateway->credentialValue('secret_key'));
        $base = strtolower((string) ($gateway->credentialValue('base_url') ?: 'https://api.credocentral.com'));
        $demo = str_contains($base, 'credodemo');
        $want = $demo ? '0' : '1';
        $env = $demo ? 'demo (api.credodemo.com)' : 'live (api.credocentral.com)';
        $tail = fn (string $k) => $k === '' ? '(empty)' : substr($k, 0, 4) . '…';

        // Only clear contradictions block the test; a format not seen before
        // still goes to Credo, which has the final say.
        if ($secret !== '' && preg_match('/^[01]PUB/i', $secret)) {
            return "The Secret key field holds a PUBLIC key ({$tail($secret)}). Paste the secret key (0PRI… demo, 1PRI… live).";
        }
        if ($public !== '' && preg_match('/^[01]PRI/i', $public)) {
            return "The Public key field holds a SECRET key ({$tail($public)}). Swap the two keys.";
        }
        foreach (['Public' => $public, 'Secret' => $secret] as $name => $k) {
            if (preg_match('/^[01](PUB|PRI)/i', $k) && $k[0] !== $want) {
                return "The $name key ({$tail($k)}) is a " . ($k[0] === '0' ? 'demo' : 'live') . " key but the base URL is $env. Use " . ($want === '0' ? 'demo keys (0PUB/0PRI) with https://api.credodemo.com' : 'live keys (1PUB/1PRI) with https://api.credocentral.com') . '.';
            }
        }

        if (preg_match('/^[01]PUB/i', $public) && preg_match('/^[01]PRI/i', $secret) && $public[0] !== $secret[0]) {
            return 'The Public and Secret keys are from different environments (one demo, one live). Copy both from the same Credo dashboard.';
        }

        return null;
    }

    /**
     * What this server actually sent, for comparing with a call that works
     * elsewhere (2026-11-18: keys worked from a PC but not from the server).
     * Shows only the ends of each key, and this server's outgoing IP.
     */
    private static function credoDiagnostics(PaymentGateway $gateway): string
    {
        $mask = function (?string $k): string {
            $k = (string) $k;
            $clean = trim($k);

            return $clean === '' ? '(empty)' : substr($clean, 0, 6) . '…' . substr($clean, -4) . ($clean !== $k ? ' (has spaces or line breaks around it)' : '');
        };
        try {
            $ip = trim((string) \Illuminate\Support\Facades\Http::timeout(4)->get('https://api.ipify.org')->body());
        } catch (\Throwable) {
            $ip = 'unknown';
        }

        return 'Keys used: public ' . $mask($gateway->credentialValue('public_key')) . ', secret ' . $mask($gateway->credentialValue('secret_key')) . '. Server IP: ' . ($ip !== '' ? $ip : 'unknown') . '.';
    }
}
