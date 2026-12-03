<?php

namespace App\Http\Middleware;

use App\Models\Payment\IdempotencyKey;
use App\Models\Payment\PaymentGatewayLog;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key support for the payment-initiate routes (2026-10-10).
 *
 * The client sends one `Idempotency-Key` per payment intent and resends the
 * SAME key if it retries (a timeout, a dropped connection, a double click).
 * The first request runs; a repeat with the same key and the same body gets
 * the stored response back (header `Idempotent-Replayed: true`) instead of
 * starting a second payment. Same key with a different body → 422
 * IDEMPOTENCY_KEY_REUSED; a repeat while the first is still running → 409
 * IDEMPOTENCY_IN_PROGRESS. A 5xx is not stored, so the client can retry it.
 * Keys are per user and pruned after 24 hours (payments:reconcile-pending).
 * Requests without the header pass straight through.
 */
class EnsureIdempotentRequest
{
    /** A key still "in progress" after this long belonged to a request that died; it may be retried. */
    private const STALE_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        $user = $request->user();
        if (! $request->isMethod('POST') || $key === null || $user === null) {
            return $next($request);
        }

        if (strlen($key) < 8 || strlen($key) > 100) {
            return response()->json(['message' => 'Idempotency-Key must be 8–100 characters.', 'code' => 'IDEMPOTENCY_KEY_INVALID'], 422);
        }

        // Canonical body (keys sorted at every level, 2026-11-16): a retry that
        // sends the same fields in another order is the same request, not
        // IDEMPOTENCY_KEY_REUSED.
        $hash = hash('sha256', $request->method() . ' ' . $request->path() . ' ' . json_encode(self::canonical($request->all())));

        try {
            $record = IdempotencyKey::query()->create(['user_id' => $user->id, 'key' => $key, 'route' => mb_substr($request->path(), 0, 150), 'request_hash' => $hash]);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) { // anything but a duplicate key
                throw $e;
            }

            $existing = IdempotencyKey::query()->where('user_id', $user->id)->where('key', $key)->firstOrFail();

            if ($existing->request_hash !== $hash) {
                Log::channel('payments')->warning('Idempotency-Key reused with a different request', ['userId' => $user->id, 'route' => $request->path()]);

                return response()->json(['message' => 'This Idempotency-Key was already used for a different request.', 'code' => 'IDEMPOTENCY_KEY_REUSED'], 422);
            }

            if ($existing->response_status === null) {
                if ($existing->created_at->diffInSeconds(now()) < self::STALE_SECONDS) {
                    return response()->json(['message' => 'This payment request is still being processed. Please wait a moment.', 'code' => 'IDEMPOTENCY_IN_PROGRESS'], 409);
                }
                $existing->delete(); // the first request died mid-way; let this one run

                return $this->handle($request, $next);
            }

            Log::channel('payments')->info('Idempotent replay — returned the stored response instead of starting another payment', ['userId' => $user->id, 'route' => $request->path(), 'status' => $existing->response_status]);
            PaymentGatewayLog::record(['event_type' => 'IDEMPOTENT_REPLAY', 'source' => 'initiate', 'reference_number' => $existing->response_body['data']['reference'] ?? $existing->response_body['reference'] ?? $existing->response_body['referenceNumber'] ?? null, 'ip_address' => $request->ip(), 'message' => "Retried request on {$request->path()} answered from Idempotency-Key record #{$existing->id}."]);

            return response()->json($existing->response_body, $existing->response_status)->header('Idempotent-Replayed', 'true');
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            $record->delete();
        } else {
            $record->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => json_decode((string) $response->getContent(), true),
                'completed_at' => now(),
            ]);
        }

        return $response;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'canonical'], $value);
    }
}
