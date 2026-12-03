<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admission\Requests\InitiateStagePaymentRequest;
use App\Modules\Admission\Services\AdmissionStageProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Dynamic Admission, API_CONTRACTS.md §4 — the applicant's own resolved stage progress + actions. */
class AdmissionStageProgressController extends Controller
{
    public function __construct(private readonly AdmissionStageProgressService $stages)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json(['data' => $this->stages->resolve($user)]);
    }

    /** Super admin: how one applicant's stages are resolved (2026-11-19). GET /admission/diagnostics/stages?email= */
    public function diagnose(Request $request): JsonResponse
    {
        $actor = $this->authenticatedUser($request);
        abort_unless($actor->isSuperAdmin(), Response::HTTP_FORBIDDEN, 'Super admins only.');
        $key = (string) $request->query('email', '');
        $user = \App\Models\User::query()->where('email', $key)->orWhere('username', $key)->first();
        abort_if($user === null, Response::HTTP_NOT_FOUND, 'No user with that email or username.');

        return response()->json(['data' => ['explain' => $this->stages->explainSteps($user), 'stages' => $this->stages->resolve($user)]]);
    }

    public function acknowledge(Request $request, string $key): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json(['data' => $this->stages->acknowledge($user, $key)]);
    }

    public function uploadDocuments(Request $request, string $key): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $files = collect($request->file('documents', []))->filter()->all();
        abort_if(empty($files), Response::HTTP_UNPROCESSABLE_ENTITY, 'No documents provided.');

        return response()->json(['data' => $this->stages->uploadDocuments($user, $key, $files)]);
    }

    public function deleteDocument(Request $request, string $key, string $docKey): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json(['data' => $this->stages->deleteDocument($user, $key, $docKey)]);
    }

    public function initiatePayment(InitiateStagePaymentRequest $request, string $key): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $amount = $request->filled('amount') ? (float) $request->validated('amount') : null;

        try {
            $result = $this->stages->initiatePayment($user, $key, $amount);

            // Bug fixed 2026-09-16, confirmed live in two stages. First:
            // this used to return $result completely raw and unwrapped —
            // {paymentId, referenceNumber, checkoutUrl, virtualAccount,
            // otpRequired, authUrl, status} — while every sibling method
            // in this controller wraps its payload in {"data": ...}. Fixed
            // by adding that envelope. Second, confirmed live immediately
            // after via the real frontend network response: the frontend's
            // admissionService.initiateStagePayment()
            // (src/app/(admission)/services/admissionService.ts, the
            // run.online repo) has always read `data.authorizationUrl` and
            // `data.reference` off this exact route's raw response — NOT
            // `gateway_url`/`checkoutUrl` (that field naming only matches
            // PaymentController's older, separate fee-initiate routes, a
            // wrong assumption in the first pass at this fix). Sending
            // `gateway_url` here left the frontend's `result.gateway_url`
            // undefined, so its `if (result.gateway_url)` redirect check
            // in PaymentStageSection.tsx silently never fired — no error,
            // just no redirect, exactly what was reported. `authorizationUrl`
            // is the one true field name for THIS route specifically.
            return response()->json(['data' => [
                'authorizationUrl' => $result['checkoutUrl'],
                'reference' => $result['referenceNumber'],
                'virtualAccount' => $result['virtualAccount'],
                'otpRequired' => $result['otpRequired'],
                'authUrl' => $result['authUrl'],
                'majorProgramId' => $result['majorProgramId'],
                'majorProgramName' => $result['majorProgramName'],
                // 2026-10-10 — see PaymentService::initiatePayment()'s double-payment guard.
                'status' => $result['status'] ?? 'PENDING',
                'alreadyPaid' => $result['alreadyPaid'] ?? false,
                'reused' => $result['reused'] ?? false,
                'expiresAt' => $result['expiresAt'] ?? null,
            ]]);
        } catch (HttpExceptionInterface $e) {
            // Symfony's HttpException (what abort_if/abort_unless/abort()
            // throw) itself extends RuntimeException, so the broader catch
            // below would otherwise also swallow every genuine 4xx this
            // method already throws on purpose (STAGE_NOT_FOUND 404,
            // WRONG_STAGE_TYPE/AMOUNT_BELOW_MINIMUM/"No fee type
            // configured" 422, STAGE_NOT_CURRENT 409) and relabel them as
            // a 502 gateway error — caught and confirmed live 2026-09-16
            // while verifying the fix below, before this guard existed.
            // Real HTTP-status exceptions always pass through unchanged.
            throw $e;
        } catch (RuntimeException $e) {
            // Same pattern as PaymentController::gatewayErrorResponse() —
            // the gateway clients (CredoGatewayClient, FcmbGatewayClient)
            // only ever throw a bare RuntimeException (never an
            // HttpException), for missing configuration or a non-2xx
            // response from the gateway itself. This route called
            // PaymentService::initiatePayment() directly (via
            // AdmissionStageProgressService) with no catch of its own, so
            // a gateway failure fell through to Laravel's generic 500
            // handler as a bare "Server Error" with no detail in
            // production (APP_DEBUG is off there) — confirmed live 2026-
            // 09-16 (A26 follow-up). Surfacing it as the same clean 502
            // the generic /fees/payments/initiate route already returns.
            Log::error('Admission stage payment gateway initiation failed', ['error' => $e->getMessage(), 'userId' => $user->id, 'stageKey' => $key]);

            return response()->json(['message' => 'Payment gateway error: ' . $e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }
}
