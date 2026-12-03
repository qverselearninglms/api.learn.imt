<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\SettlementAccount;
use App\Modules\Fee\Controllers\Concerns\AuthorizesPaymentRouting;
use App\Modules\Fee\Requests\CreateSettlementAccountRequest;
use App\Modules\Fee\Requests\ResolveSettlementAccountRequest;
use App\Modules\Fee\Requests\UpdateSettlementAccountRequest;
use App\Modules\Fee\Services\BankListService;
use App\Modules\Fee\Services\SettlementAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment routing (proposal, 2026-09-29) §4-5. */
class SettlementAccountController extends Controller
{
    use AuthorizesPaymentRouting;

    public function __construct(private readonly SettlementAccountService $accounts)
    {
    }

    public function banks(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'settlement-accounts.view');

        return response()->json(['data' => BankListService::all()]);
    }

    public function resolve(ResolveSettlementAccountRequest $request): JsonResponse
    {
        $this->requirePermission($request, 'settlement-accounts.manage');
        $data = $request->validated();

        return response()->json(['data' => $this->accounts->resolveAccountName($data['bankCode'], $data['accountNumber'])]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.view');

        return response()->json(['data' => $this->accounts->list($user, $request)]);
    }

    public function store(CreateSettlementAccountRequest $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.manage');
        $data = $request->validated();
        $account = $this->accounts->create(['majorProgramId' => $data['majorProgramId'] ?? null] + $data, $user);

        return response()->json(['data' => $this->accounts->serialize($account)], 201);
    }

    public function update(UpdateSettlementAccountRequest $request, SettlementAccount $settlementAccount): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.manage');
        $account = $this->accounts->update($settlementAccount, $request->validated(), $user);

        return response()->json(['data' => $this->accounts->serialize($account)]);
    }

    public function destroy(Request $request, SettlementAccount $settlementAccount): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.manage');
        $this->accounts->delete($settlementAccount, $user);

        return response()->json(null, 204);
    }

    /** Q-PR-7, closed 2026-10-04 — manual retry for a still-PENDING/FAILED gateway link. */
    public function retryProvisioning(Request $request, SettlementAccount $settlementAccount): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.manage');
        $account = $this->accounts->retryProvisioning($settlementAccount, $user);

        return response()->json(['data' => $this->accounts->serialize($account)]);
    }
}
