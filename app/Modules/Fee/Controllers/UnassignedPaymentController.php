<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Fee\Requests\AssignUnassignedPaymentRequest;
use App\Modules\Fee\Requests\HoldUnassignedPaymentsRequest;
use App\Modules\Fee\Services\UnassignedPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Unassigned payments (2026-12-03): Credo receipts that belong to no portal
 * account yet. Super admins, like the rest of Payment checks.
 */
class UnassignedPaymentController extends Controller
{
    public function __construct(private readonly UnassignedPaymentService $payments) {}

    /** GET /fees/payment-checks/unassigned?status=UNASSIGNED|ASSIGNED */
    public function index(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $request->validate(['status' => ['nullable', Rule::in(['UNASSIGNED', 'ASSIGNED'])]]);

        return response()->json(['data' => $this->payments->list($request->query('status'))]);
    }

    /** POST /fees/payment-checks/unassigned/from-credo-export { transRefs? } */
    public function hold(HoldUnassignedPaymentsRequest $request): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $result = $this->payments->holdFromCredoExport($request->validated()['transRefs'] ?? null, $actor);

        return response()->json(['data' => $result + ['items' => $this->payments->list(null)]]);
    }

    /** GET /fees/payment-checks/unassigned/{id}/options?userId= */
    public function options(Request $request, int $id): JsonResponse
    {
        $this->superAdmin($request);
        $request->validate(['userId' => ['required', 'integer']]);

        return response()->json(['data' => $this->payments->options($id, $request->integer('userId'))]);
    }

    /** POST /fees/payment-checks/unassigned/{id}/assign { userId, invoiceId | feeTypeId, sessionId?, note? } */
    public function assign(AssignUnassignedPaymentRequest $request, int $id): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => $this->payments->assign($id, $request->validated(), $actor)]);
    }

    private function superAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $user->loadMissing('roles');
        abort_unless($user->roles->contains(fn ($r) => strtolower($r->name) === 'super_admin'), 403, 'Only a super admin can use Payment checks.');

        return $user;
    }
}
