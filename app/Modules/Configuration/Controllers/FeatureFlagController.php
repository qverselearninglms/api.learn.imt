<?php

namespace App\Modules\Configuration\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Configuration\FeatureFlag;
use App\Models\Configuration\FeatureRegistry;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Configuration\Requests\UpdateFeatureFlagsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

class FeatureFlagController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * Every authenticated role reads this — it's what gates feature-flagged
     * UI/behavior across the whole portal, not an admin-only setting. Only
     * the write side (update(), below) is restricted.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['flags' => $this->activeFlagState()]);
    }

    public function update(UpdateFeatureFlagsRequest $request): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $requested = $request->validated()['flags'];

        $registry = FeatureRegistry::query()->get()->keyBy('key');
        // Registry keys not present in the request keep their current state, so the
        // dependency graph is checked against the full resulting state, not just the diff.
        $merged = array_merge($this->activeFlagState($registry), $requested);

        $fieldErrors = [];
        foreach ($merged as $feature => $enabled) {
            if (! $enabled || ! $registry->has($feature)) {
                continue;
            }

            foreach ($registry[$feature]->dependencies ?? [] as $dependency) {
                if (empty($merged[$dependency])) {
                    $fieldErrors[$feature] = "{$feature} depends on {$dependency}";
                    break;
                }
            }
        }

        if ($fieldErrors) {
            return response()->json(['success' => false, 'error' => 'Dependency validation failed', 'fieldErrors' => $fieldErrors], Response::HTTP_BAD_REQUEST);
        }

        foreach ($requested as $feature => $enabled) {
            if (! $registry->has($feature)) {
                continue;
            }

            $existingFlag = FeatureFlag::query()->where('feature', $feature)->first();
            $oldEnabled = $existingFlag !== null ? (bool) $existingFlag->enabled : (bool) $registry[$feature]->default_enabled;

            $flag = FeatureFlag::query()->updateOrCreate(
                ['feature' => $feature],
                ['enabled' => $enabled, 'updated_by' => $admin->id]
            );

            $this->audit->log([
                'userId' => $admin->id,
                'action' => 'UPDATE',
                'entityType' => 'FeatureFlag',
                'entityId' => $flag->id,
                'oldValues' => ['enabled' => $oldEnabled],
                'newValues' => ['enabled' => $enabled],
            ]);
        }

        return response()->json(['success' => true, 'flags' => $this->activeFlagState($registry)]);
    }

    private function activeFlagState(?Collection $registry = null): array
    {
        $registry ??= FeatureRegistry::query()->get()->keyBy('key');
        $enabledByFeature = FeatureFlag::query()->whereIn('feature', $registry->keys())->pluck('enabled', 'feature');

        return $registry->keys()
            ->mapWithKeys(fn (string $key) => [$key => (bool) ($enabledByFeature[$key] ?? $registry[$key]->default_enabled)])
            ->all();
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('super_admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
