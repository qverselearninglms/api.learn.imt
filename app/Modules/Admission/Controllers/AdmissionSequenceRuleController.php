<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionSequenceRuleSetting;
use App\Models\User;
use App\Modules\Admission\Requests\SetSequenceRuleRequest;
use App\Modules\Admission\Services\AdmissionSequenceRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A24, "Dynamic, Major-Program-Scoped Sequence Rules" (approved by
 * product 2026-09-15) — API_CONTRACTS.md §1-2. Admin-only; lets an admin
 * see and toggle which of the 6 fixed Precedence
 * INVALID_STAGE_SEQUENCE checks apply to a given scope.
 */
class AdmissionSequenceRuleController extends Controller
{
    public function __construct(private readonly AdmissionSequenceRuleService $rules)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $majorProgramId = $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;

        return response()->json(['data' => $this->rules->resolve($majorProgramId)]);
    }

    public function update(SetSequenceRuleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $setting = $this->rules->setRule(
            $payload['majorProgramId'] ?? null,
            $payload['ruleCode'],
            $payload['enabled'],
            $admin
        );

        return response()->json(['data' => $this->serialize($setting)]);
    }

    public function destroy(Request $request, AdmissionSequenceRuleSetting $setting): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->rules->clearOverride($setting, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(AdmissionSequenceRuleSetting $s): array
    {
        return [
            'id' => $s->id,
            'majorProgramId' => $s->major_program_id,
            'ruleCode' => $s->rule_code,
            'enabled' => $s->enabled,
            'source' => 'own',
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
