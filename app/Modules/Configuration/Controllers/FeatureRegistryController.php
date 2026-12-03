<?php

namespace App\Modules\Configuration\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Configuration\FeatureFlag;
use App\Models\Configuration\FeatureRegistry;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Configuration\Requests\UpsertFeatureRegistryRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FeatureRegistryController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $registry = FeatureRegistry::query()->orderBy('key')->get();

        return response()->json(['registry' => $registry->map(fn (FeatureRegistry $r) => $this->serialize($r))->values()->all()]);
    }

    public function store(UpsertFeatureRegistryRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        // withTrashed so re-registering a soft-deleted key resurrects it instead of hitting the unique constraint.
        $registry = FeatureRegistry::withTrashed()->where('key', $payload['key'])->first();
        $isNew = $registry === null;
        $old = $isNew ? null : $registry->only(['key', 'label', 'category', 'dependencies', 'default_enabled']);

        $attributes = [
            'label' => $payload['label'],
            'category' => $payload['category'] ?? null,
            'dependencies' => $payload['dependencies'] ?? [],
            'default_enabled' => $payload['defaultEnabled'] ?? false,
        ];

        if ($registry) {
            $registry->fill($attributes);
            $registry->deleted_at = null;
            $registry->save();
        } else {
            $registry = FeatureRegistry::create(['key' => $payload['key']] + $attributes);
        }

        FeatureFlag::query()->firstOrCreate(
            ['feature' => $registry->key],
            ['enabled' => $registry->default_enabled, 'updated_by' => $admin->id]
        );

        $this->audit->log([
            'userId' => $admin->id,
            'action' => $isNew ? 'CREATE' : 'UPDATE',
            'entityType' => 'FeatureRegistry',
            'entityId' => $registry->id,
            'oldValues' => $old,
            'newValues' => $payload,
        ]);

        return response()->json(['success' => true, 'registry' => $this->serialize($registry, withTimestamps: true)]);
    }

    public function destroy(Request $request, string $key): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $registry = FeatureRegistry::query()->where('key', $key)->first();

        if (! $registry) {
            return response()->json(['success' => false, 'error' => "Feature '{$key}' not found"], Response::HTTP_NOT_FOUND);
        }

        $old = $registry->only(['key', 'label', 'category', 'dependencies', 'default_enabled']);
        $registry->delete();

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'DELETE',
            'entityType' => 'FeatureRegistry',
            'entityId' => $registry->id,
            'oldValues' => $old,
        ]);

        return response()->json(['success' => true, 'message' => "Feature '{$key}' soft-deleted successfully"]);
    }

    private function serialize(FeatureRegistry $r, bool $withTimestamps = false): array
    {
        $data = [
            'id' => $r->id,
            'key' => $r->key,
            'label' => $r->label,
            'category' => $r->category,
            'dependencies' => $r->dependencies ?? [],
            'defaultEnabled' => $r->default_enabled,
        ];

        if ($withTimestamps) {
            $data['createdAt'] = optional($r->created_at)?->toISOString();
            $data['updatedAt'] = optional($r->updated_at)?->toISOString();
        }

        return $data;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
