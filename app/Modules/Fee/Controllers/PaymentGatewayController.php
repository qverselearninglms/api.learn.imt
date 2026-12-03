<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Controllers\Concerns\AuthorizesPaymentRouting;
use App\Modules\Fee\Requests\CreatePaymentGatewayRequest;
use App\Modules\Fee\Requests\UpdatePaymentGatewayRequest;
use App\Modules\Fee\Services\GatewayProviderCatalog;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment routing (proposal, 2026-09-29) §1-2 — provider catalog + gateway CRUD/test. */
class PaymentGatewayController extends Controller
{
    use AuthorizesPaymentRouting;

    public function __construct(private readonly PaymentGatewayAdminService $gateways)
    {
    }

    public function providers(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'payment-gateways.manage');

        return response()->json(['data' => GatewayProviderCatalog::all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'payment-gateways.view');

        return response()->json(['data' => $this->gateways->list()]);
    }

    public function store(CreatePaymentGatewayRequest $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');
        $gateway = $this->gateways->create($request->validated(), $user);

        return response()->json(['data' => $this->gateways->serialize($gateway)], 201);
    }

    public function update(UpdatePaymentGatewayRequest $request, PaymentGateway $gateway): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');
        $gateway = $this->gateways->update($gateway, $request->validated(), $user);

        return response()->json(['data' => $this->gateways->serialize($gateway)]);
    }

    public function destroy(Request $request, PaymentGateway $gateway): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');
        $this->gateways->delete($gateway, $user);

        return response()->json(null, 204);
    }

    public function test(Request $request, PaymentGateway $gateway): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');

        return response()->json(['data' => $this->gateways->test($gateway, $user)]);
    }
}
