<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\SplitRule;
use App\Modules\Fee\Controllers\Concerns\AuthorizesPaymentRouting;
use App\Modules\Fee\Requests\UpsertSplitRuleRequest;
use App\Modules\Fee\Services\SplitRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment routing (proposal, 2026-09-29) §6. */
class SplitRuleController extends Controller
{
    use AuthorizesPaymentRouting;

    public function __construct(private readonly SplitRuleService $splitRules)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'settlement-accounts.view');

        return response()->json(['data' => $this->splitRules->list($user, $request)]);
    }

    public function upsert(UpsertSplitRuleRequest $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'split-rules.manage');
        $data = $request->validated();
        $existed = isset($data['id']);
        $rule = $this->splitRules->upsert($data, $user);

        return response()->json(['data' => $this->splitRules->serialize($rule)], $existed ? 200 : 201);
    }

    public function destroy(Request $request, SplitRule $splitRule): JsonResponse
    {
        $user = $this->requirePermission($request, 'split-rules.manage');
        $this->splitRules->delete($splitRule, $user);

        return response()->json(null, 204);
    }
}
