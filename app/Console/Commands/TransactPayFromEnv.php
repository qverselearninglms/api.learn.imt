<?php

namespace App\Console\Commands;

use App\Models\Payment\PaymentGateway;
use App\Models\User;
use App\Modules\Fee\Services\GatewayAssignmentService;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sets up the TransactPay gateway from .env (config/services.php `transactpay`):
 *
 *   TRANSACTPAY_PUBLIC_KEY=PGW-PUBLICKEY-...
 *   TRANSACTPAY_SECRET_KEY=PGW-SECRETKEY-...
 *   TRANSACTPAY_ENCRYPTION_KEY=...           (shown on the TransactPay dashboard)
 *   TRANSACTPAY_BASE_URL=                    
 *   TRANSACTPAY_MAKE_DEFAULT=true            (make it the default gateway)
 *
 * Creates the gateway if there is none, otherwise updates the existing one
 * (only the keys that changed), enables it, optionally makes it the default,
 * and prints the webhook URL to give TransactPay. Keys are stored encrypted
 * like keys typed on the Payment Gateways screen; .env wins on every run.
 * .github/workflows/deploy.yml runs it on every deploy, after the control account. Nothing happens when no
 * TRANSACTPAY_* key is set.
 */
class TransactPayFromEnv extends Command
{
    protected $signature = 'payments:transactpay-from-env';

    protected $description = 'Create/update the TransactPay gateway from the TRANSACTPAY_* .env variables and print its webhook URL';

    private const FIELDS = ['public_key', 'secret_key', 'encryption_key', 'base_url'];

    public function handle(PaymentGatewayAdminService $gateways, GatewayAssignmentService $assignments): int
    {
        $env = collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => trim((string) config("services.transactpay.$f"))]);
        $required = $env->only(['public_key', 'secret_key', 'encryption_key']);

        if ($required->filter()->isEmpty()) {
            $this->line('TRANSACTPAY_* keys are not set in .env; TransactPay gateway left as it is.');

            return self::SUCCESS;
        }
        if ($missing = $required->filter(fn ($v) => $v === '')->keys()->map(fn ($f) => 'TRANSACTPAY_' . strtoupper($f))->implode(', ')) {
            $this->error("Incomplete TransactPay settings in .env, missing: $missing. Nothing was changed.");

            return self::FAILURE;
        }

        $actor = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->orderBy('id')->first();
        if ($actor === null) {
            $this->error('No super admin account exists to record this change against. Create one first.');

            return self::FAILURE;
        }

        try {
            $gateway = PaymentGateway::query()->with('credentials')->where('provider', PaymentGatewayResolver::TRANSACTPAY)->orderBy('id')->first();
            if ($gateway === null) {
                $gateway = $gateways->create([
                    'provider' => PaymentGatewayResolver::TRANSACTPAY,
                    'displayName' => (string) config('services.transactpay.display_name'),
                    'isEnabled' => true,
                    'credentials' => $env->filter(fn ($v) => $v !== '')->all(),
                ], $actor);
                $this->info("TransactPay gateway created (id {$gateway->id}).");
            } else {
                // Only send what changed: unchanged keys keep the gateway's health status.
                $changed = $env->filter(fn ($v, $f) => $v !== '' && $v !== (string) $gateway->credentialValue($f))->all();
                $gateway = $gateways->update($gateway, array_filter([
                    'isEnabled' => true,
                    'credentials' => $changed ?: null,
                ], fn ($v) => $v !== null), $actor);
                $this->info($changed === []
                    ? "TransactPay gateway (id {$gateway->id}) already matches .env; enabled."
                    : 'TransactPay gateway (id ' . $gateway->id . ') updated from .env: ' . implode(', ', array_keys($changed)) . '.');
            }

            if (config('services.transactpay.make_default')) {
                $current = $assignments->effectiveGateway(null);
                if ($current === null || $current->id !== $gateway->id) {
                    $assignments->setDefault($gateway->id, 'Set from .env (TRANSACTPAY_MAKE_DEFAULT=true)', $actor);
                    $this->info('TransactPay is now the default gateway.');
                }
            }
        } catch (Throwable $e) {
            $this->error('TransactPay setup failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->line('Environment: ' . $gateway->effectiveEnvironment() . ' (from the keys).');
        $this->line('Webhook URL for the TransactPay dashboard:');
        $this->line('  ' . rtrim((string) config('app.url'), '/') . '/api/v1/fees/payments/webhook/' . $gateway->id);

        return self::SUCCESS;
    }
}
