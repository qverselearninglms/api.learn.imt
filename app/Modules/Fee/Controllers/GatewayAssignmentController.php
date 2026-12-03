<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Fee\Controllers\Concerns\AuthorizesPaymentRouting;
use App\Modules\Fee\Requests\SetGatewayAssignmentRequest;
use App\Modules\Fee\Requests\SetDefaultGatewayRequest;
use App\Modules\Fee\Services\GatewayAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment routing (proposal, 2026-09-29) §3 — program routing, default, history. */
class GatewayAssignmentController extends Controller
{
    use AuthorizesPaymentRouting;

    public function __construct(private readonly GatewayAssignmentService $assignments)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'payment-gateways.manage');

        return response()->json(['data' => $this->assignments->list()]);
    }

    public function setDefault(SetDefaultGatewayRequest $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');
        $data = $request->validated();
        $this->assignments->setDefault($data['gatewayId'] ?? null, $data['reason'], $user);

        return response()->json(['data' => ['defaultGatewayId' => $data['gatewayId'] ?? null]]);
    }

    public function setAssignment(SetGatewayAssignmentRequest $request, int $majorProgramId): JsonResponse
    {
        $user = $this->requirePermission($request, 'payment-gateways.manage');
        $data = $request->validated();
        $row = $this->assignments->setAssignment($majorProgramId, $data['gatewayId'] ?? null, $data['fallbackGatewayId'] ?? null, $data['autoFailover'] ?? false, $data['reason'], $user);

        $all = $this->assignments->list();
        $serialized = collect($all['assignments'])->firstWhere('majorProgramId', $row->major_program_id);

        return response()->json(['data' => $serialized]);
    }

    public function history(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'payment-gateways.manage');
        $majorProgramId = $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;

        return response()->json(['data' => $this->assignments->history($majorProgramId)]);
    }
}
